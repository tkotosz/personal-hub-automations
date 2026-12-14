<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * One start of a rule and how it went: what started it (the trigger's values), where it is, every
 * step's record, the step it is at, what it waits for (events, or a time: a delay, a retry's
 * pause, a wait's timeout), when it started and ended, why it failed. A run waiting is kept in
 * the database, so it survives restarts.
 */
final class Run
{
    /** A run is stopped as timed out after this many days. */
    public const int MAX_DAYS = 7;
    /** A rule starting more often than this in an hour pauses itself. */
    public const int MAX_STARTS_PER_HOUR = 20;
    /** Finished runs are kept this many days. */
    public const int KEEP_DAYS = 30;

    /**
     * @param non-empty-string $id
     * @param ?string $startKey what started it once (an event's id, a schedule's slot); null by hand
     * @param array<string, mixed> $trigger
     * @param list<StepRecord> $steps
     * @param list<WaitFor> $waitingFor the events it waits for, their values resolved
     */
    public function __construct(
        public readonly string $id,
        public readonly string $ruleId,
        public readonly string $ruleName,
        public readonly ?string $startKey,
        public readonly array $trigger,
        public private(set) RunStatus $status,
        public private(set) array $steps,
        public private(set) int $next,
        public private(set) array $waitingFor,
        public private(set) ?DateTimeImmutable $resumeAt,
        public readonly DateTimeImmutable $startedAt,
        public private(set) ?DateTimeImmutable $finishedAt,
        public private(set) ?string $error,
    ) {
    }

    /**
     * A new run, its first step due now.
     *
     * @param non-empty-string $id
     * @param array<string, mixed> $trigger
     */
    public static function start(string $id, Rule $rule, ?string $startKey, array $trigger, DateTimeImmutable $at): self
    {
        return new self(
            $id,
            $rule->id,
            $rule->name,
            $startKey,
            $trigger,
            RunStatus::Running,
            [],
            0,
            [],
            null,
            $at,
            null,
            null,
        );
    }

    /** What its steps can refer to: the trigger, the run, the results so far. */
    public function values(): Values
    {
        $steps = [];
        foreach ($this->steps as $record) {
            $steps[$record->id] = $record->result;
        }

        return new Values([
            'trigger' => $this->trigger,
            'run' => ['id' => $this->id, 'ruleId' => $this->ruleId, 'startedAt' => $this->startedAt->format(DATE_ATOM)],
            'steps' => $steps,
        ]);
    }

    /** The record of the step at hand, if it was started. */
    public function record(string $step): ?StepRecord
    {
        foreach ($this->steps as $record) {
            if ($record->id === $step) {
                return $record;
            }
        }

        return null;
    }

    /** A step's record, new or replacing the one it had. */
    public function keep(StepRecord $record): void
    {
        foreach ($this->steps as $index => $kept) {
            if ($kept->id === $record->id) {
                $this->steps[$index] = $record;

                return;
            }
        }
        $this->steps[] = $record;
    }

    /** The step at hand is over: the next one is due now. */
    public function moveOn(): void
    {
        ++$this->next;
        $this->status = RunStatus::Running;
        $this->waitingFor = [];
        $this->resumeAt = null;
    }

    /** The step at hand is due again (a call's retry). */
    public function resume(): void
    {
        $this->status = RunStatus::Running;
        $this->waitingFor = [];
        $this->resumeAt = null;
    }

    /**
     * Waits: for one of the events (until the time: then it fails), or for the time only.
     *
     * @param list<WaitFor> $events
     */
    public function wait(array $events, DateTimeImmutable $until): void
    {
        $this->status = RunStatus::Waiting;
        $this->waitingFor = $events;
        $this->resumeAt = $until;
    }

    public function finish(RunStatus $status, DateTimeImmutable $at, ?string $error): void
    {
        $this->status = $status;
        $this->finishedAt = $at;
        $this->error = $error;
        $this->waitingFor = [];
        $this->resumeAt = null;
    }

    /** Whether it is past the run's 7 days. */
    public function tooOld(DateTimeImmutable $now): bool
    {
        return Duration::days(self::MAX_DAYS)->after($this->startedAt) <= $now;
    }
}
