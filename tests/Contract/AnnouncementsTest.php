<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Domain\Document;
use App\Domain\DocumentCheck;
use App\Domain\Notification;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\Urgency;
use App\Infrastructure\Events\OutboxAnnouncements;
use App\Infrastructure\InMemory\InMemoryAnnouncements;
use App\Infrastructure\InMemory\InMemoryRules;
use App\Infrastructure\Postgres\Connection;
use App\Infrastructure\Postgres\PostgresRules;
use Closure;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;
use Tkotosz\CloudEventsOutbox\EventRecorder;
use Tkotosz\CloudEventsOutbox\Pdo\PdoOutbox;
use Turnout\Database\Migrations;

/**
 * A contract test: a notification is recorded by the in-memory announcements the application tests
 * use and by the outbox the service runs on, inside a transaction open or outside any (the worker
 * runs steps outside one). PostgreSQL runs when `TEST_DATABASE_URL` is set.
 */
final class AnnouncementsTest extends TestCase
{
    private static ?PDO $pdo = null;

    /** @return iterable<string, array{Closure(): array{InMemoryAnnouncements|OutboxAnnouncements, Closure(): int, Rules}}> */
    public static function adapters(): iterable
    {
        yield 'in memory' => [static function (): array {
            $rules = new InMemoryRules();
            $announcements = new InMemoryAnnouncements($rules);

            return [$announcements, static fn (): int => count($announcements->notifications), $rules];
        }];
        yield 'outbox in PostgreSQL' => [static function (): array {
            $pdo = self::postgres();
            $outbox = new OutboxAnnouncements(new EventRecorder(new PdoOutbox($pdo), 'automations'), $pdo);

            return [$outbox, static fn (): int => self::outbox($pdo), new PostgresRules($pdo)];
        }];
    }

    protected function tearDown(): void
    {
        if (self::$pdo !== null) {
            self::$pdo->exec('DROP SCHEMA IF EXISTS contract_test CASCADE');
            self::$pdo = null;
        }
    }

    /** @param Closure(): array{InMemoryAnnouncements|OutboxAnnouncements, Closure(): int, Rules} $adapter */
    #[DataProvider('adapters')]
    public function testANotificationIsRecordedOutsideATransaction(Closure $adapter): void
    {
        [$announcements, $count] = $adapter();

        $announcements->notify(new Notification('r1', 'run:r1:ready', 'Ready', null, '/videos', Urgency::Low));

        self::assertSame(1, $count());
    }

    /** @param Closure(): array{InMemoryAnnouncements|OutboxAnnouncements, Closure(): int, Rules} $adapter */
    #[DataProvider('adapters')]
    public function testOnlyOneOfTwoQueuedAlertsCanNotify(Closure $adapter): void
    {
        [$announcements, $count, $rules] = $adapter();
        $document = DocumentCheck::read([
            'trigger' => ['event' => 'sync.item.received'],
            'steps' => [['notify' => ['title' => 'Ready', 'once' => true]]],
        ]);
        self::assertInstanceOf(Document::class, $document);
        $now = new DateTimeImmutable('2026-12-17T09:00:00Z');
        $id = '01a28000-0000-7000-8000-000000000042';
        $rules->add(new Rule($id, 'Movie', $document, true, null, true, $now, $now));
        $first = new Notification('r1', 'run:r1', 'First', null, null, Urgency::Normal);
        $second = new Notification('r2', 'run:r2', 'Second', null, null, Urgency::Normal);

        self::assertTrue($announcements->notifyOnce($id, $first, $now));
        self::assertFalse($rules->get($id)?->enabled);
        self::assertFalse($announcements->notifyOnce($id, $second, $now));
        self::assertSame(1, $count());
    }

    public function testInsideAnOpenTransactionItJoinsIt(): void
    {
        $pdo = self::postgres();
        $outbox = new OutboxAnnouncements(new EventRecorder(new PdoOutbox($pdo), 'automations'), $pdo);

        $pdo->beginTransaction();
        $outbox->notify(new Notification('r1', 'run:r1:ready', 'Ready', null, null, Urgency::Low));
        self::assertTrue($pdo->inTransaction());
        $pdo->rollBack();

        self::assertSame(0, self::outbox($pdo));
    }

    private static function outbox(PDO $pdo): int
    {
        $count = $pdo->query('SELECT COUNT(*) FROM outbox');

        return $count === false ? 0 : (int) $count->fetchColumn();
    }

    private static function postgres(): PDO
    {
        $url = getenv('TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('No PostgreSQL: set TEST_DATABASE_URL');
        }
        self::$pdo = Connection::fromUrl($url);
        self::$pdo->exec(
            'DROP SCHEMA IF EXISTS contract_test CASCADE; CREATE SCHEMA contract_test; '
            . 'SET search_path TO contract_test',
        );
        new Migrations(self::$pdo, dirname(__DIR__, 2) . '/migrations')->run();

        return self::$pdo;
    }
}
