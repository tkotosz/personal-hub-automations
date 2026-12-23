<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Application\AdvanceRuns\AdvanceRuns;
use App\Application\AdvanceRuns\Data\AdvanceRound;
use App\Application\AnswerDecision\AnswerDecision;
use App\Application\AnswerDecision\Data\Answer;
use App\Application\RunRule\Data\HandRun;
use App\Application\RunRule\RunRule;
use App\Application\SaveRule\Data\RuleInput;
use App\Application\SaveRule\SaveRule;
use App\Domain\Announcements;
use App\Domain\CallAnswer;
use App\Domain\Choice;
use App\Domain\Decision;
use App\Domain\DecisionStatus;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\RunStatus;
use App\Domain\Urgency;
use App\Infrastructure\Events\OutboxAnnouncements;
use App\Infrastructure\Postgres\Connection;
use App\Infrastructure\Postgres\PostgresRules;
use App\Infrastructure\Postgres\PostgresRuns;
use App\Infrastructure\Postgres\SqlDecisions;
use App\Tests\Doubles\StandInCatalog;
use App\Tests\Doubles\StandInServices;
use App\Tests\TestContainer;
use Closure;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;
use Turnout\Database\Migrations;
use Turnout\Pipelines;

/**
 * The decisions' store in PostgreSQL and in the SQLite the application tests use, on the same cases;
 * and one question answered end to end in PostgreSQL, where a run is read back from what was kept.
 */
final class DecisionsTest extends TestCase
{
    private static ?PDO $postgres = null;

    /** @return iterable<string, array{Closure(): PDO}> */
    public static function databases(): iterable
    {
        yield 'SQLite' => [TestContainer::database(...)];
        yield 'PostgreSQL' => [self::postgres(...)];
    }

    protected function tearDown(): void
    {
        self::$postgres?->exec('DROP SCHEMA decisions_test CASCADE');
        self::$postgres = null;
    }

    /** @param Closure(): PDO $database */
    #[DataProvider('databases')]
    public function testADecisionIsReadBackAsItWasKept(Closure $database): void
    {
        $store = new SqlDecisions($database());
        $asked = self::decision('d1', 'rule:r1', 'k1', '2026-12-20T10:00:00Z');
        $store->save($asked);

        self::assertEquals($asked, $store->get('d1'));
        self::assertEquals($asked, $store->asked('rule:r1', 'k1'));
        self::assertNull($store->asked('rule:r2', 'k1'));
        self::assertNull($store->get('d2'));

        $asked->answer(1, 'By hand', 'run1', new DateTimeImmutable('2026-12-21T10:00:00Z'));
        $asked->reopen('It did not work.');
        $asked->answer(0, null, null, new DateTimeImmutable('2026-12-22T10:00:00Z'));
        $store->save($asked);

        self::assertEquals($asked, $store->get('d1'));
    }

    /** @param Closure(): PDO $database */
    #[DataProvider('databases')]
    public function testTheyAreListedNewestFirstAndPurgedOnceEnded(Closure $database): void
    {
        $store = new SqlDecisions($database());
        $old = self::decision('d1', 'agent:claude', 'k1', '2026-12-20T10:00:00Z');
        $store->save($old);
        $store->save(self::decision('d2', 'agent:claude', 'k2', '2026-12-21T10:00:00Z'));
        $store->save(self::decision('d3', 'agent:gemini', 'k1', '2026-12-22T10:00:00Z'));
        $old->withdraw(new DateTimeImmutable('2026-12-20T12:00:00Z'));
        $store->save($old);

        $first = $store->page(null, null, 2, 0);
        self::assertSame(['d3', 'd2'], array_column($first->decisions, 'id'));
        self::assertTrue($first->hasNextPage);
        self::assertSame(3, $first->totalCount);
        self::assertSame(['d1'], array_column($store->page(null, null, 2, 2)->decisions, 'id'));
        $open = $store->page(DecisionStatus::Open, 'agent:claude', 10, 0);
        self::assertSame(['d2'], array_column($open->decisions, 'id'));
        self::assertSame(1, $open->totalCount);

        self::assertSame(0, $store->purge(new DateTimeImmutable('2026-12-20T12:00:00Z')));
        self::assertSame(1, $store->purge(new DateTimeImmutable('2026-12-30T12:00:00Z')));
        self::assertNull($store->get('d1'));
        self::assertNotNull($store->get('d2'));
    }

    public function testAnAnswerRunsItsStepsFromWhatWasKept(): void
    {
        $db = self::postgres();
        $container = TestContainer::create([
            PDO::class => $db,
            Runs::class => new PostgresRuns($db),
            Rules::class => new PostgresRules($db),
            Announcements::class => OutboxAnnouncements::class,
        ]);
        $container->get(StandInCatalog::class)->offer('example_read', ['id: ID!']);
        $container->get(StandInCatalog::class)->offer('example_write', ['name: String', 'again: String'], 'writes');
        $container->get(StandInServices::class)->answer('example_read', new CallAnswer(['name' => 'One'], []));
        $container->get(StandInServices::class)->answer('example_write', new CallAnswer(['id' => 'w1'], []));
        $pipelines = $container->get(Pipelines::class);
        $rule = $pipelines->run(SaveRule::class, new RuleInput(null, 'Example', [
            'trigger' => ['manual' => ['inputs' => ['id']]],
            'steps' => [
                ['id' => 'read', 'call' => 'example_read', 'inputs' => ['id' => '{{ trigger.inputs.id }}']],
                ['ask' => ['question' => 'Write {{ steps.read.name }}?', 'choices' => [['label' => 'Yes', 'do' => [
                    ['id' => 'first', 'call' => 'example_write', 'inputs' => ['name' => '{{ steps.read.name }}']],
                    ['call' => 'example_write', 'inputs' => [
                        'name' => '{{ trigger.inputs.id }}', 'again' => '{{ steps.first.id }}',
                    ]],
                ]]]]],
            ],
        ], true));
        self::assertInstanceOf(Rule::class, $rule);
        self::assertInstanceOf(Run::class, $pipelines->run(RunRule::class, new HandRun($rule->id, ['id' => 'x'])));
        $pipelines->run(AdvanceRuns::class, new AdvanceRound(10));
        $store = new SqlDecisions($db);
        $asked = $store->page(DecisionStatus::Open, null, 10, 0)->decisions[0];
        self::assertSame('Write One?', $asked->question);
        self::assertSame("rule:$rule->id", $asked->source);
        self::assertSame(['name' => 'x', 'again' => '{{ steps.first.id }}'], $asked->actions(0)[1]['details']);

        $answered = $pipelines->run(AnswerDecision::class, new Answer($asked->id, 0, null, true));
        self::assertInstanceOf(Decision::class, $answered);
        $pipelines->run(AdvanceRuns::class, new AdvanceRound(10));

        self::assertSame(RunStatus::Succeeded, $container->get(Runs::class)->get($answered->runId ?? '')?->status);
        self::assertSame(
            [['name' => 'One'], ['name' => 'x', 'again' => 'w1']],
            $container->get(StandInServices::class)->callsOf('example_write'),
        );
        self::assertSame(DecisionStatus::Answered, $store->get($asked->id)?->status);
    }

    private static function decision(string $id, string $source, string $key, string $at): Decision
    {
        self::assertNotSame('', $id);

        return new Decision(
            $id,
            $source,
            $key,
            'Example',
            'Do it?',
            null,
            '/mail',
            Urgency::Low,
            [
                new Choice('Yes', [['call' => 'example_write', 'inputs' => ['id' => '{{ steps.a.id }}']]]),
                new Choice('No', []),
            ],
            ['event' => 'example.item.ready'],
            ['a'],
            ['trigger' => ['data' => ['id' => 'x']], 'steps' => ['a' => ['id' => 'y']]],
            'button',
            null,
            new DateTimeImmutable($at),
            new DateTimeImmutable('2027-01-20T10:00:00Z'),
        );
    }

    private static function postgres(): PDO
    {
        $url = getenv('TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('Requires standalone PostgreSQL.');
        }
        $pdo = Connection::fromUrl($url);
        $pdo->exec('DROP SCHEMA IF EXISTS decisions_test CASCADE; CREATE SCHEMA decisions_test;'
            . ' SET search_path TO decisions_test');
        new Migrations($pdo, dirname(__DIR__, 2) . '/migrations')->run();

        return self::$postgres = $pdo;
    }
}
