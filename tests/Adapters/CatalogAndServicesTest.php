<?php

declare(strict_types=1);

namespace App\Tests\Adapters;

use App\Domain\CallAnswer;
use App\Domain\Tool;
use App\Domain\ToolInput;
use App\Infrastructure\Catalog\FileCatalog;
use App\Infrastructure\Http\HttpServices;
use App\Infrastructure\Telemetry\TracedChain;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

use function Safe\json_decode;

/**
 * The adapters to the platform: the catalog read from the files personal-hub's bin/compose-schema
 * writes (a made-up copy in fixtures/catalog), and the services called over HTTP (a mock client).
 */
final class CatalogAndServicesTest extends TestCase
{
    public function testTheCatalogHasTheRunningServicesToolsAndEvents(): void
    {
        $catalog = new FileCatalog(__DIR__ . '/fixtures/catalog');

        self::assertSame(
            ['wornways_delete_video', 'wornways_render', 'wornways_render_status', 'wornways_share'],
            array_map(static fn (Tool $tool): string => $tool->name, $catalog->tools()),
            'only operations marked @mcpTool, only of services running',
        );
        self::assertSame(['wornways.video.*', 'wornways.render.failed', 'hello.greeting.*'], $catalog->events());
        $render = $catalog->tool('wornways_render');
        self::assertNotNull($render);
        self::assertSame('wornways', $render->service);
        self::assertSame('Renders. Plays at /videos?video=<id>.', $render->description);
        self::assertEquals([
            new ToolInput('preset', 'String', false),
            new ToolInput('activityIds', '[ID!]', false),
            new ToolInput('first', 'Int', false),
        ], $render->inputs);
        self::assertTrue($render->writes);
        self::assertFalse($render->destructive);
        self::assertStringNotContainsString('@mcpTool', $render->operation, 'sent without the directive');
        self::assertStringStartsWith('mutation WornwaysRender(', $render->operation);
        self::assertTrue($catalog->tool('wornways_delete_video')?->destructive, 'a delete…');
        self::assertTrue($catalog->tool('wornways_share')?->destructive, 'confirm: "always"');
        self::assertFalse($catalog->tool('wornways_render_status')?->writes);
        self::assertTrue($catalog->tool('wornways_render_status')->inputs[0]->required);
        self::assertSame('http://wornways:8080/graphql/admin', $catalog->address('wornways'));
    }

    public function testNoCatalogYetCannotBeRead(): void
    {
        $this->expectException(RuntimeException::class);

        new FileCatalog(__DIR__ . '/fixtures/none')->tools();
    }

    public function testACallSendsTheOperationAsTheOwnerAndAnswersDataAndUserErrors(): void
    {
        $sent = [];
        $http = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$sent): MockResponse {
            $sent[] = [
                $method,
                $url,
                self::at($options, 'normalized_headers', 'authorization', '0') ?? '',
                json_decode(is_string($options['body'] ?? null) ? $options['body'] : '', true),
                self::at($options, 'normalized_headers', 'x-hub-client', '0') ?? '',
            ];

            return new JsonMockResponse(['data' => ['deleteVideo' => [
                'video' => null,
                'userErrors' => [['path' => ['id'], 'code' => 'NOT_FOUND', 'message' => 'no such video']],
            ]]]);
        });
        $catalog = new FileCatalog(__DIR__ . '/fixtures/catalog');
        $tool = $catalog->tool('wornways_delete_video') ?? throw new RuntimeException('no tool');

        $answer = new HttpServices($http, $catalog, 'owner.secret')->call($tool, ['id' => 'v1']);

        self::assertSame('POST', $sent[0][0]);
        self::assertSame('http://wornways:8080/graphql/admin', $sent[0][1]);
        self::assertSame('authorization: Bearer owner.secret', $sent[0][2]);
        self::assertSame('x-hub-client: automations', $sent[0][4]);
        self::assertSame(['id' => 'v1'], self::at($sent[0][3], 'variables'));
        self::assertSame('WornwaysDeleteVideo', self::at($sent[0][3], 'operationName'));
        self::assertSame([['code' => 'NOT_FOUND', 'message' => 'no such video']], $answer->userErrors);
        self::assertSame(
            ['deleteVideo' => [
                'video' => null,
                'userErrors' => [['path' => ['id'], 'code' => 'NOT_FOUND', 'message' => 'no such video']],
            ]],
            $answer->data,
        );
    }

    /** The value at the keys, in arrays within arrays; null when there is none. */
    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    public function testACallGoesOnInTheTraceOfItsRun(): void
    {
        $catalog = new FileCatalog(__DIR__ . '/fixtures/catalog');
        $tool = $catalog->tool('wornways_render_status') ?? throw new RuntimeException('no tool');
        $sent = '';
        $http = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$sent): MockResponse {
            $sent = self::at($options, 'normalized_headers', 'traceparent', '0') ?? '';

            return new MockResponse('{"data":{"renderStatus":null}}');
        });
        $services = new HttpServices($http, $catalog, 'owner.secret');

        new TracedChain(new TracerProvider()->getTracer('test'))->within(
            '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01',
            static fn (): CallAnswer => $services->call($tool, ['id' => 'v1']),
        );

        self::assertIsString($sent);
        self::assertStringStartsWith('traceparent: 00-0af7651916cd43dd8448eb211c80319c-', $sent);
    }

    public function testGraphQLErrorsAndServicesDownThrow(): void
    {
        $catalog = new FileCatalog(__DIR__ . '/fixtures/catalog');
        $tool = $catalog->tool('wornways_render_status') ?? throw new RuntimeException('no tool');
        $failures = [
            new JsonMockResponse(['errors' => [['message' => 'Cannot query field']]]),
            new MockResponse('Bad gateway', ['http_code' => 502]),
            new MockResponse('', ['error' => 'Connection refused']),
        ];
        foreach ($failures as $response) {
            try {
                new HttpServices(new MockHttpClient($response), $catalog, 't')->call($tool, ['id' => 'r1']);
                self::fail('It answered');
            } catch (RuntimeException $exception) {
                self::assertStringStartsWith('wornways ', $exception->getMessage());
            }
        }
    }
}
