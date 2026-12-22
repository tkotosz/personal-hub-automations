<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Application\ListRules\ReadModel\ListedRules;
use App\Application\ListRuns\ReadModel\ListedRuns;
use App\Domain\Document;
use App\Domain\DocumentCheck;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\RunStatus;
use App\Domain\StepRecord;
use App\Domain\StepStatus;
use App\Domain\TriggerKind;
use App\Domain\WaitFor;
use App\Infrastructure\InMemory\InMemoryRules;
use App\Infrastructure\InMemory\InMemoryRuns;
use App\Infrastructure\Postgres\Connection;
use App\Infrastructure\Postgres\PostgresRules;
use App\Infrastructure\Postgres\PostgresRuns;
use App\Infrastructure\Uuid7;
use Closure;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;
use Turnout\Database\Migrations;

/**
 * A contract test: the same cases for the in-memory rules and runs the application tests use and
 * the PostgreSQL ones the service runs on. PostgreSQL runs when `TEST_DATABASE_URL` is set (`make
 * test` sets it to a database of its own): each case in a schema of its own, dropped after it.
 */
final class RulesAndRunsTest extends TestCase
{
    private static ?PDO $pdo = null;

    /** @return iterable<string, array{Closure(): array{Rules&ListedRules, Runs&ListedRuns}}> */
    public static function adapters(): iterable
    {
        yield 'in memory' => [static fn (): array => [new InMemoryRules(), new InMemoryRuns()]];
        yield 'PostgreSQL' => [static fn (): array => self::postgres()];
    }

    protected function tearDown(): void
    {
        if (self::$pdo !== null) {
            self::$pdo->exec('DROP SCHEMA IF EXISTS contract_test CASCADE');
            self::$pdo = null;
        }
    }

    /** @param Closure(): array{Rules&ListedRules, Runs&ListedRuns} $adapters */
    #[DataProvider('adapters')]
    public function testARuleIsKeptChangedListedByNameAndDeleted(Closure $adapters): void
    {
        [$rules] = $adapters();
        $b = self::rule('b rule', ['event' => 'activities.activity.imported']);
        $a = self::rule('A rule', ['schedule' => ['every' => 'day', 'at' => '06:30']]);
        $rules->add($b);
        $rules->add($a);

        $b->change('B rule', $b->document, false, new DateTimeImmutable('2026-12-15T09:00:00.123Z'));
        $b->pause('Too often.', new DateTimeImmutable('2026-12-15T09:00:00.123Z'));
        $rules->save($b);

        $page = $rules->page(1, 0);
        self::assertSame(['A rule'], array_map(static fn (Rule $r): string => $r->name, $page->rules));
        self::assertTrue($page->hasNextPage);
        self::assertSame(2, $page->totalCount);
        $kept = $rules->get($b->id);
        self::assertNotNull($kept);
        self::assertSame('B rule', $kept->name);
        self::assertFalse($kept->enabled);
        self::assertSame('Too often.', $kept->pausedReason);
        self::assertFalse($kept->notifyOnFailure);
        self::assertSame($b->document->raw, $kept->document->raw);
        self::assertSame('2026-12-15T09:00:00.123', $kept->updatedAt->format('Y-m-d\TH:i:s.v'));
        self::assertSame(
            [$a->id],
            array_map(static fn (Rule $r): string => $r->id, $rules->enabled(TriggerKind::Schedule)),
        );
        self::assertSame([], $rules->enabled(TriggerKind::Event), 'the paused one is off');

        $rules->delete($a->id);
        self::assertNull($rules->get($a->id));
        self::assertNull($rules->get('not an id'));
    }

    /** @param Closure(): array{Rules&ListedRules, Runs&ListedRuns} $adapters */
    #[DataProvider('adapters')]
    public function testARunIsStartedOncePerKeyAndSavedWithItsSteps(Closure $adapters): void
    {
        [, $runs] = $adapters();
        $rule = self::rule('Rule', ['event' => 'activities.activity.imported']);
        $at = new DateTimeImmutable('2026-12-15T08:00:00.000Z');
        $trigger = ['kind' => 'event', 'data' => ['id' => 'a1']];
        $run = Run::start(Uuid7::at($at), $rule, 'event:e1', $trigger, $at, 'trace-1');

        self::assertTrue($runs->start($run));
        self::assertFalse($runs->start(Run::start(Uuid7::at($at), $rule, 'event:e1', [], $at)), 'the same key');
        self::assertTrue($runs->start(Run::start(Uuid7::at($at), $rule, null, [], $at)), 'by hand: no key');

        $run->keep(new StepRecord(
            'render',
            'call',
            StepStatus::Done,
            ['preset' => 'highlight'],
            ['renderVideo' => ['render' => ['id' => 'r1']]],
            null,
            2,
            $at,
            $at,
        ));
        $run->moveOn();
        $run->keep(new StepRecord('done', 'wait', StepStatus::Waiting, null, null, null, 1, $at, null));
        $run->wait(
            [new WaitFor('wornways.video.rendered', ['data.jobId' => 'r1'])],
            new DateTimeImmutable('2026-12-15T10:00:00.000Z'),
        );
        $runs->save($run);

        $kept = $runs->get($run->id);
        self::assertNotNull($kept);
        self::assertSame(RunStatus::Waiting, $kept->status);
        self::assertSame(1, $kept->next);
        self::assertSame('trace-1', $kept->trace);
        self::assertSame(['kind' => 'event', 'data' => ['id' => 'a1']], $kept->trigger);
        self::assertEquals([new WaitFor('wornways.video.rendered', ['data.jobId' => 'r1'])], $kept->waitingFor);
        self::assertSame('2026-12-15T10:00:00', $kept->resumeAt?->format('Y-m-d\TH:i:s'));
        self::assertSame(['renderVideo' => ['render' => ['id' => 'r1']]], $kept->record('render')?->result);
        self::assertSame(2, $kept->record('render')->attempts);
        self::assertSame(StepStatus::Waiting, $kept->record('done')?->status);
        self::assertSame(
            [$run->id],
            array_map(static fn (Run $r): string => $r->id, $runs->waitingFor('wornways.video.rendered')),
        );
        self::assertSame([], $runs->waitingFor('wornways.render.failed'));
        self::assertSame(2, $runs->countedSince($rule->id, $at), 'a rule without a check: counted from the start');
        self::assertSame(0, $runs->countedSince($rule->id, new DateTimeImmutable('2026-12-15T08:00:01Z')));
        $kept->counts(new DateTimeImmutable('2026-12-15T09:00:00.000Z'));
        $runs->save($kept);
        self::assertSame(
            '2026-12-15T08:00:00',
            $runs->get($run->id)?->countedAt?->format('Y-m-d\TH:i:s'),
            'counting once: the first time stays',
        );
    }

    /** @param Closure(): array{Rules&ListedRules, Runs&ListedRuns} $adapters */
    #[DataProvider('adapters')]
    public function testRunsAreDueWhenRunningTheirTimeHasComeOrPastSevenDays(Closure $adapters): void
    {
        [, $runs] = $adapters();
        $rule = self::rule('Rule', ['event' => 'activities.activity.imported']);
        $now = new DateTimeImmutable('2026-12-15T08:00:00Z');
        $running = Run::start(Uuid7::at($now), $rule, 'a', [], new DateTimeImmutable('2026-12-15T07:00:00Z'));
        $later = Run::start(Uuid7::at($now), $rule, 'b', [], new DateTimeImmutable('2026-12-15T07:01:00Z'));
        $later->wait([], new DateTimeImmutable('2026-12-15T09:00:00Z'));
        $due = Run::start(Uuid7::at($now), $rule, 'c', [], new DateTimeImmutable('2026-12-15T07:02:00Z'));
        $due->wait([], new DateTimeImmutable('2026-12-15T08:00:00Z'));
        $old = Run::start(Uuid7::at($now), $rule, 'd', [], new DateTimeImmutable('2026-12-08T07:00:00Z'));
        $old->wait([new WaitFor('x.y.z', [])], new DateTimeImmutable('2026-12-16T00:00:00Z'));
        $ended = Run::start(Uuid7::at($now), $rule, 'e', [], new DateTimeImmutable('2026-11-01T07:00:00Z'));
        $ended->finish(RunStatus::Succeeded, new DateTimeImmutable('2026-11-01T07:00:01Z'), null);
        foreach ([$running, $later, $due, $old, $ended] as $run) {
            $runs->start($run);
            $runs->save($run);
        }

        self::assertSame(
            [$old->id, $running->id, $due->id],
            array_map(static fn (Run $r): string => $r->id, $runs->due($now, 10)),
        );
        self::assertSame(
            [$old->id, $running->id, $later->id, $due->id],
            array_map(static fn (Run $r): string => $r->id, $runs->unfinished($rule->id)),
            'oldest first',
        );
        $page = $runs->page($rule->id, RunStatus::Waiting, 2, 0);
        self::assertSame(
            [$due->id, $later->id],
            array_map(static fn (Run $r): string => $r->id, $page->runs),
            'newest first',
        );
        self::assertSame(3, $page->totalCount);
        self::assertTrue($page->hasNextPage);

        self::assertSame(1, $runs->purge(new DateTimeImmutable('2026-11-15T00:00:00Z')));
        self::assertNull($runs->get($ended->id));
        self::assertSame(4, $runs->page(null, null, 10, 0)->totalCount);
    }

    /** @param array<string, mixed> $trigger */
    private static function rule(string $name, array $trigger): Rule
    {
        $document = DocumentCheck::read(['trigger' => $trigger, 'steps' => [['delay' => '1m']]]);
        if (!$document instanceof Document) {
            throw new LogicException('no document');
        }
        $at = new DateTimeImmutable('2026-12-15T08:00:00.000Z');

        return new Rule(Uuid7::at(new DateTimeImmutable()), $name, $document, true, null, true, $at, $at);
    }

    /** @return array{PostgresRules, PostgresRuns} */
    private static function postgres(): array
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

        return [new PostgresRules(self::$pdo), new PostgresRuns(self::$pdo)];
    }
}
