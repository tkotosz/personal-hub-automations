<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Application\AdvanceRuns\AdvanceRuns;
use App\Application\AdvanceRuns\Data\AdvanceRound;
use App\Application\ControlRun\ControlRun;
use App\Application\ControlRun\Data\Decision;
use App\Application\RunRule\Data\HandRun;
use App\Application\RunRule\RunRule;
use App\Application\SaveRule\Data\RuleInput;
use App\Application\SaveRule\SaveRule;
use App\Application\Shared\ReminderManager;
use App\Application\Shared\RunSteps;
use App\Application\StartScheduled\Data\ScheduleRound;
use App\Application\StartScheduled\Data\Started;
use App\Application\StartScheduled\StartScheduled;
use App\Application\TakeEvent\Data\EventArrived;
use App\Application\TakeEvent\TakeEvent;
use App\Domain\Announcements;
use App\Domain\CallAnswer;
use App\Domain\Chain;
use App\Domain\Reminder;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\RunStatus;
use App\Domain\Scheduler;
use App\Domain\Services;
use App\Domain\Tool;
use App\Infrastructure\Events\OutboxAnnouncements;
use App\Infrastructure\Postgres\Connection;
use App\Infrastructure\Postgres\PostgresRules;
use App\Infrastructure\Postgres\PostgresRuns;
use App\Infrastructure\Telemetry\TracedChain;
use App\Presentation\Events\HandleEvent;
use App\Tests\Doubles\SettableClock;
use App\Tests\Doubles\StandInCatalog;
use App\Tests\TestContainer;
use CloudEvents\V1\CloudEvent;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tkotosz\Container\Container;
use Turnout\Database\Migrations;
use Turnout\Pipelines;

use function Safe\preg_match;

final class ExecutionTest extends TestCase
{
    private PDO $db;
    private PDO $other;

    protected function setUp(): void
    {
        $url = getenv('TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('Requires standalone PostgreSQL.');
        }
        $this->db = Connection::fromUrl($url);
        $this->other = Connection::fromUrl($url);
        $schema = 'execution_' . bin2hex(random_bytes(6));
        $this->db->exec("CREATE SCHEMA $schema; SET search_path TO $schema");
        $this->other->exec("SET search_path TO $schema; SET lock_timeout='100ms'");
        new Migrations($this->db, dirname(__DIR__, 2) . '/migrations')->run();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $name = $this->db->query('SELECT current_schema()');
            $schema = $name === false ? null : $name->fetchColumn();
            if (is_string($schema) && str_starts_with($schema, 'execution_')) {
                $this->db->exec("DROP SCHEMA $schema CASCADE");
            }
        }
    }

    private function worker(PDO $db, ?Services $client = null, bool $tracing = false): Container
    {
        return TestContainer::create([
            PDO::class => $db,
            Runs::class => new PostgresRuns($db),
            Rules::class => new PostgresRules($db),
            Announcements::class => OutboxAnnouncements::class,
            ...($client === null ? [] : [Services::class => $client]),
            // the tests run without OpenTelemetry: a tracer of its own where the traces are looked at
            ...($tracing ? [Chain::class => new TracedChain(new TracerProvider()->getTracer('test'))] : []),
        ]);
    }

    public function testClaimsExcludeAnotherWorkerAndRestartAdvancesTheSlotOnce(): void
    {
        $first = $this->worker($this->db);
        $second = $this->worker($this->other);
        $p = $first->get(Pipelines::class);
        $rule = $p->run(SaveRule::class, new RuleInput(null, 'Routine', [
            'trigger' => ['schedule' => ['every' => '1h']], 'steps' => [['notify' => ['title' => 'Good morning']]],
        ], true));
        self::assertInstanceOf(Rule::class, $rule);
        $second->get(SettableClock::class)->later('PT3H');
        $first->get(Scheduler::class)->atomic(function () use ($second): void {
            try {
                $second->get(Scheduler::class)->atomic(static fn (): bool => true);
                self::fail('Concurrent claim was allowed');
            } catch (PDOException $e) {
                self::assertSame('55P03', $e->getCode());
            }
        });
        $started = $second->get(Pipelines::class)->run(StartScheduled::class, new ScheduleRound());
        self::assertEquals(new Started(1), $started);
        $first->get(SettableClock::class)->later('PT3H');
        self::assertEquals(new Started(0), $p->run(StartScheduled::class, new ScheduleRound()));
        $now = $first->get(SettableClock::class)->now();
        $due = $first->get(Runs::class)->due($now, 10);
        self::assertCount(1, $due);
        self::assertSame('2026-12-15T11:00:00+00:00', $due[0]->trigger['slot']);
        $first->get(RunSteps::class)->advance($due[0], $now);
        $second->get(RunSteps::class)->advance($due[0], $now);
        self::assertSame(1, $this->notifications());
    }

    public function testSuccessfulWriteLostBeforeSavingCannotBeRepeatedAndStaleResultIsFenced(): void
    {
        $second = $this->worker($this->other);
        $client = new class ($second) implements Services {
            public int $calls = 0;

            public function __construct(private Container $worker)
            {
            }

            public function call(Tool $tool, array $inputs, ?string $key = null): CallAnswer
            {
                ++$this->calls;
                $clock = $this->worker->get(SettableClock::class);
                $clock->later('PT2M');
                $due = $this->worker->get(Runs::class)->due($clock->now(), 1);
                foreach ($due as $run) {
                    $this->worker->get(RunSteps::class)->advance($run, $clock->now());
                }
                return new CallAnswer(['id' => 'late'], []);
            }
        };
        $first = $this->worker($this->db, $client);
        $first->get(StandInCatalog::class)->offer('example_write', [], 'writes');
        $p = $first->get(Pipelines::class);
        $rule = $p->run(SaveRule::class, new RuleInput(null, 'Write', [
            'trigger' => ['manual' => []], 'steps' => [['call' => 'example_write'], ['notify' => ['title' => 'Done']]],
        ], true));
        self::assertInstanceOf(Rule::class, $rule);
        $hand = new HandRun($rule->id, [], 'request-1');
        $run = $p->run(RunRule::class, $hand);
        self::assertInstanceOf(Run::class, $run);
        $again = $p->run(RunRule::class, $hand);
        self::assertInstanceOf(Run::class, $again);
        self::assertSame($run->id, $again->id);
        $first->get(RunSteps::class)->advance($run, $first->get(SettableClock::class)->now());
        self::assertSame(1, $client->calls);
        self::assertSame(RunStatus::Uncertain, $first->get(Runs::class)->get($run->id)?->status);
        self::assertSame(0, $this->notifications());
        $p->run(ControlRun::class, new Decision($run->id, 'ACCEPT', ['id' => 'verified']));
        $first->get(RunSteps::class)->advance($run, $first->get(SettableClock::class)->now());
        self::assertSame(1, $this->notifications());
        self::assertSame(1, $client->calls);
    }

    public function testReceiptDuringAnEarlierStepSurvivesEditsAndRestarts(): void
    {
        $worker = $this->worker($this->db);
        $worker->get(StandInCatalog::class)->events = ['example.item.ready'];
        $p = $worker->get(Pipelines::class);
        $doc = ['trigger' => ['manual' => []], 'steps' => [['delay' => '1m'],
            ['wait' => ['event' => 'example.item.ready', 'match' => ['data.id' => 'one']]],
            ['notify' => ['title' => 'Ready']]]];
        $rule = $p->run(SaveRule::class, new RuleInput(null, 'Old', $doc, true));
        self::assertInstanceOf(Rule::class, $rule);
        $run = $p->run(RunRule::class, new HandRun($rule->id, []));
        self::assertInstanceOf(Run::class, $run);
        $worker->get(RunSteps::class)->advance($run, $worker->get(SettableClock::class)->now());
        $p->run(TakeEvent::class, new EventArrived('e', 'example.item.ready', 'example', null, '', ['id' => 'one']));
        $doc['steps'] = [['stop' => true]];
        self::assertInstanceOf(Rule::class, $p->run(SaveRule::class, new RuleInput($rule->id, 'New', $doc, true)));
        $restart = $this->worker($this->other);
        $restart->get(SettableClock::class)->later('PT2M');
        $restart->get(RunSteps::class)->advance($run, $restart->get(SettableClock::class)->now());
        self::assertSame(RunStatus::Succeeded, $restart->get(Runs::class)->get($run->id)?->status);
        self::assertSame(1, $this->notifications());
    }

    public function testOutboxRollbackAndRepair(): void
    {
        $worker = $this->worker($this->db);
        $manager = $worker->get(ReminderManager::class);
        $scheduler = $worker->get(Scheduler::class);
        $r = $scheduler->atomic(fn () =>
            $manager->save(['title' => 'Dentist', 'date' => '2026-12-15', 'time' => '09:00']));
        self::assertInstanceOf(Reminder::class, $r);
        $scheduler->forget($r->id);
        $now = $worker->get(SettableClock::class)->now();
        try {
            $scheduler->atomic(function () use ($manager, $now): void {
                $manager->due($now);
                self::assertSame(1, $this->notifications());
                throw new RuntimeException('crash');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('crash', $exception->getMessage());
        }
        self::assertSame(0, $this->notifications());
        foreach ([$this->other, $this->db] as $db) {
            $this->worker($db)->get(Pipelines::class)->run(StartScheduled::class, new ScheduleRound());
        }
        self::assertSame(1, $this->notifications());
    }

    public function testSuccessfulRemoteEffectFollowedByFailedCommitBlocksOnRestart(): void
    {
        $client = new class ($this->other) implements Services {
            public int $writes = 0;

            public function __construct(private PDO $other)
            {
            }

            public function call(Tool $tool, array $inputs, ?string $key = null): CallAnswer
            {
                ++$this->writes;
                // The claim is committed. Reject only the subsequent attempt to save the answer.
                $this->other->exec("ALTER TABLE runs ADD CONSTRAINT crash CHECK (dispatch IS NOT NULL)");
                return new CallAnswer(['id' => 'written'], []);
            }
        };
        $first = $this->worker($this->db, $client);
        $first->get(StandInCatalog::class)->offer('example_write', [], 'writes');
        $p = $first->get(Pipelines::class);
        $rule = $p->run(SaveRule::class, new RuleInput(null, 'Write', [
            'trigger' => ['manual' => []], 'steps' => [['call' => 'example_write']],
        ], true));
        self::assertInstanceOf(Rule::class, $rule);
        $run = $p->run(RunRule::class, new HandRun($rule->id, []));
        self::assertInstanceOf(Run::class, $run);
        try {
            $first->get(RunSteps::class)->advance($run, $first->get(SettableClock::class)->now());
            self::fail('Expected the save to fail');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('crash', $error->getMessage());
        }
        $this->other->exec('ALTER TABLE runs DROP CONSTRAINT crash');
        $second = $this->worker($this->other, $client);
        $second->get(StandInCatalog::class)->offer('example_write', [], 'writes');
        $clock = $second->get(SettableClock::class);
        $clock->later('PT2M');
        $second->get(RunSteps::class)->advance($run, $clock->now());
        self::assertSame(RunStatus::Uncertain, $second->get(Runs::class)->get($run->id)?->status);
        self::assertSame(1, $client->writes);
        self::assertSame([], $second->get(Runs::class)->due($clock->now(), 1));
    }

    public function testTimeoutWinsAtBoundaryAndRedeliveryCannotResumeOrReportTwice(): void
    {
        $worker = $this->worker($this->db);
        $worker->get(StandInCatalog::class)->events = ['example.item.ready'];
        $p = $worker->get(Pipelines::class);
        $rule = $p->run(SaveRule::class, new RuleInput(null, 'Wait', [
            'trigger' => ['manual' => []],
            'steps' => [['wait' => ['event' => 'example.item.ready'], 'timeout' => '1m']],
        ], true));
        self::assertInstanceOf(Rule::class, $rule);
        $run = $p->run(RunRule::class, new HandRun($rule->id, []));
        self::assertInstanceOf(Run::class, $run);
        $clock = $worker->get(SettableClock::class);
        $engine = $worker->get(RunSteps::class);
        $engine->advance($run, $clock->now());
        $clock->later('PT1M');
        $event = new EventArrived('one', 'example.item.ready', 'example', null, '', []);
        for ($i = 0; $i < 2; ++$i) {
            $p->run(TakeEvent::class, $event);
            $engine->advance($run, $clock->now());
        }
        self::assertSame(RunStatus::Failed, $worker->get(Runs::class)->get($run->id)?->status);
        self::assertSame(1, $this->notifications());
    }

    public function testWhatARunAnnouncesIsInTheTraceOfTheEventThatStartedIt(): void
    {
        $worker = $this->worker($this->db, tracing: true);
        $worker->get(StandInCatalog::class)->events = ['example.item.ready'];
        $p = $worker->get(Pipelines::class);
        $rule = $p->run(SaveRule::class, new RuleInput(null, 'Tell', [
            'trigger' => ['event' => 'example.item.ready'],
            'steps' => [['notify' => ['title' => 'Ready']], ['delay' => '1m']],
        ], true));
        self::assertInstanceOf(Rule::class, $rule);
        $traces = ['0af7651916cd43dd8448eb211c80319c', '1bf7651916cd43dd8448eb211c80319c'];
        foreach ($traces as $trace) {
            $worker->get(HandleEvent::class)(new CloudEvent(
                "event-$trace",
                'example',
                'example.item.ready',
                ['id' => $trace],
                extensions: ['traceparent' => "00-$trace-b7ad6b7169203331-01"],
            ));
        }

        // one round takes both runs up, a later one ends them
        $p->run(AdvanceRuns::class, new AdvanceRound(20));
        $worker->get(SettableClock::class)->later('PT2M');
        $p->run(AdvanceRuns::class, new AdvanceRound(20));

        self::assertSame($traces, $this->tracesOf('automations.notification.requested'));
        self::assertSame($traces, $this->tracesOf('automations.run.finished'));
    }

    public function testScheduledRunsOfOneMinuteHaveATraceEach(): void
    {
        $worker = $this->worker($this->db, tracing: true);
        $p = $worker->get(Pipelines::class);
        foreach (['One', 'Two'] as $name) {
            $p->run(SaveRule::class, new RuleInput(null, $name, [
                'trigger' => ['schedule' => ['every' => '1h']], 'steps' => [['notify' => ['title' => $name]]],
            ], true));
        }
        $worker->get(SettableClock::class)->later('PT1H');

        self::assertEquals(new Started(2), $p->run(StartScheduled::class, new ScheduleRound()));
        $p->run(AdvanceRuns::class, new AdvanceRound(20));

        $asked = $this->tracesOf('automations.notification.requested');
        self::assertCount(2, array_unique($asked));
        self::assertSame($asked, $this->tracesOf('automations.run.finished'));
    }

    /** @return list<string> the trace ids of the events of the type in the outbox, in order */
    private function tracesOf(string $type): array
    {
        $events = $this->db->prepare('SELECT event FROM outbox WHERE type = ?');
        $events->execute([$type]);
        $traces = [];
        foreach ($events->fetchAll(PDO::FETCH_COLUMN) as $event) {
            self::assertIsString($event);
            preg_match('/"traceparent":\s*"00-([0-9a-f]{32})-/', $event, $match);
            self::assertArrayHasKey(1, $match, "No trace: $event");
            $traces[] = $match[1];
        }
        sort($traces);

        return $traces;
    }

    private function notifications(): int
    {
        $q = $this->db->query("SELECT count(*) FROM outbox WHERE type='automations.notification.requested'");
        self::assertNotFalse($q);
        return (int)$q->fetchColumn();
    }
}
