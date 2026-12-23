<?php

declare(strict_types=1);

namespace App\Tests;

use App\Application\ListRules\ReadModel\ListedRules;
use App\Application\ListRuns\ReadModel\ListedRuns;
use App\Application\Shared\OwnerTimeZone;
use App\Domain\Announcements;
use App\Domain\Catalog;
use App\Domain\Rules;
use App\Domain\Runs;
use App\Domain\Services;
use App\Infrastructure\InMemory\InMemoryAnnouncements;
use App\Infrastructure\InMemory\InMemoryRules;
use App\Infrastructure\InMemory\InMemoryRuns;
use App\Tests\Doubles\SettableClock;
use App\Tests\Doubles\StandInCatalog;
use App\Tests\Doubles\StandInServices;
use DateTimeZone;
use PDO;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tkotosz\Container\Container;
use Turnout\Kernel;
use Turnout\Trace\Traces;

use function Safe\file_get_contents;

/**
 * The application's own container (config/services.php, as the kernel boots it) with the in-memory
 * rules, runs and announcements in place of PostgreSQL and the outbox, a catalog and services the
 * tests script, a clock they set (the owner in Europe/Budapest), and an SQLite database in memory
 * with the service's tables for what reads the database directly (health, metrics): what the
 * application tests (Behat calls `create()` for each scenario, behat.php), the port tests and the
 * end-to-end tests run on. No broker: nothing here sends or takes events.
 */
final class TestContainer
{
    private function __construct()
    {
    }

    /** @param array<string, string|object|null> $services more to put in place (a port test's stand-ins) */
    public static function create(array $services = []): Container
    {
        return self::kernel($services)->container();
    }

    /** @param array<string, string|object|null> $services */
    public static function kernel(array $services = []): Kernel
    {
        $rules = new InMemoryRules();
        $runs = new InMemoryRuns();
        $announcements = new InMemoryAnnouncements($rules);
        $catalog = new StandInCatalog();
        $calls = new StandInServices();
        $clock = new SettableClock();

        return Kernel::boot(dirname(__DIR__), [
            InMemoryRules::class => $rules,
            Rules::class => $rules,
            ListedRules::class => $rules,
            InMemoryRuns::class => $runs,
            Runs::class => $runs,
            ListedRuns::class => $runs,
            InMemoryAnnouncements::class => $announcements,
            Announcements::class => $announcements,
            StandInCatalog::class => $catalog,
            Catalog::class => $catalog,
            StandInServices::class => $calls,
            Services::class => $calls,
            SettableClock::class => $clock,
            ClockInterface::class => $clock,
            OwnerTimeZone::class => new OwnerTimeZone(new DateTimeZone('Europe/Budapest')),
            PDO::class => self::database(),
            // what the service logs, kept out of the tests' output
            LoggerInterface::class => new NullLogger(),
            // no runs kept: a test's failures are its own output
            Traces::class => null,
            ...$services,
        ]);
    }

    /** SQLite in memory with the tables the health and metrics endpoints read. */
    public static function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE rules (id TEXT PRIMARY KEY, enabled BOOLEAN, paused_reason TEXT)');
        $pdo->exec('CREATE TABLE runs (id TEXT PRIMARY KEY, status TEXT, steps TEXT, dispatch TEXT)');
        $pdo->exec('CREATE TABLE outbox (id TEXT PRIMARY KEY)');

        $sql = file_get_contents(dirname(__DIR__) . '/migrations/005-execution.sql');
        $sql = explode('-- Run transitions', $sql)[0];
        $pdo->exec(str_replace(
            'bigint GENERATED ALWAYS AS IDENTITY',
            'INTEGER',
            substr($sql, strpos($sql, 'CREATE TABLE work') ?: 0)
        ));
        $pdo->exec(file_get_contents(dirname(__DIR__) . '/migrations/007-decisions.sql'));

        return $pdo;
    }
}
