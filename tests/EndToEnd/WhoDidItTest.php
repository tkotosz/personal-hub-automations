<?php

declare(strict_types=1);

namespace App\Tests\EndToEnd;

use App\Presentation\Http\Middleware;
use App\Tests\TestContainer;
use Closure;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tkotosz\CloudEventsOutbox\EventRecorder;
use Tkotosz\Container\Container;

use function Safe\json_decode;

/**
 * The application's own event recorder and middleware, wired together: an event recorded in a
 * request names the client that sent it, one recorded outside a request the automations.
 */
final class WhoDidItTest extends TestCase
{
    public function testAnEventNamesWhoDidIt(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE outbox (id TEXT, type TEXT, event TEXT, recorded_at TEXT)');
        $container = TestContainer::create([PDO::class => $pdo]);

        self::assertSame('claude', self::actorOfARequest($container, $pdo, ['x-hub-client' => 'claude']));
        self::assertSame('owner', self::actorOfARequest($container, $pdo, ['x-hub-client' => 'admin-app']));
        self::assertNull(self::actorOfARequest($container, $pdo, []), 'nobody is guessed');
        self::assertSame('automations', self::record($container, $pdo), 'outside a request');
    }

    /** @param array<string, string> $headers */
    private static function actorOfARequest(Container $container, PDO $pdo, array $headers): ?string
    {
        $actor = null;
        $handler = self::handler(static function () use ($container, $pdo, &$actor): ResponseInterface {
            $actor = self::record($container, $pdo);

            return new Response();
        });
        foreach (array_reverse($container->get(Middleware::class)->middlewares()) as $class) {
            $middleware = $container->get($class);
            $next = $handler;
            $handler = self::handler(
                static fn (ServerRequestInterface $request): ResponseInterface => $middleware->process($request, $next),
            );
        }
        $handler->handle(new ServerRequest('POST', '/', $headers));

        return $actor;
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $handle */
    private static function handler(Closure $handle): RequestHandlerInterface
    {
        return new readonly class ($handle) implements RequestHandlerInterface {
            /** @param Closure(ServerRequestInterface): ResponseInterface $handle */
            public function __construct(private Closure $handle)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->handle)($request);
            }
        };
    }

    private static function record(Container $container, PDO $pdo): ?string
    {
        $pdo->beginTransaction();
        $id = $container->get(EventRecorder::class)->record('test.thing.changed', 't1', [])->getId();
        $pdo->commit();
        $read = $pdo->prepare('SELECT event FROM outbox WHERE id = ?');
        $read->execute([$id]);
        $json = $read->fetchColumn();
        self::assertIsString($json);
        $event = json_decode($json, true);
        self::assertIsArray($event);
        $actor = $event['actor'] ?? null;
        self::assertTrue($actor === null || is_string($actor));

        return $actor;
    }
}
