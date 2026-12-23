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
    /**
     * A rule whose runs count more often than this in an hour pauses itself. A run counts once it
     * passes its rule's first check, or at its start when the rule has no check: a run a check
     * stops at once (an event the rule is not about) never counts.
     */
    public const int MAX_STARTS_PER_HOUR = 20;
    /** Finished runs are kept this many days. */
    public const int KEEP_DAYS = 30;
    /** What started it (`trigger.kind`) when it carries out an answer of the owner's. */
    private const string DECISION = 'decision';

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
        /** when it counted toward its rule's limit; null until it passes the rule's first check */
        public private(set) ?DateTimeImmutable $countedAt = null,
        public readonly ?Document $snapshot = null,
        public readonly int $revision = 1,
        public readonly bool $reportFailure = true,
        public int $cursor = 0,
        public ?string $dispatch = null,
        public bool $unsafe = false,
        public int $lifetime = self::MAX_DAYS,
        /** the trace of what started it (Chain), which its steps go on in */
        public readonly ?string $trace = null,
    ) {
    }

    /**
     * A new run, its first step due now.
     *
     * @param non-empty-string $id
     * @param array<string, mixed> $trigger
     * @param ?string $trace the trace of what started it (Chain::current())
     */
    public static function start(
        string $id,
        Rule $rule,
        ?string $startKey,
        array $trigger,
        DateTimeImmutable $at,
        ?string $trace = null,
    ): self {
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
            self::countsAtStart($rule) ? $at : null,
            $rule->document,
            $rule->revision,
            $rule->notifyOnFailure,
            trace: $trace,
        );
    }

    /** Whether a run of the rule counts from its start: the rule has no check to pass first. */
    public static function countsAtStart(Rule $rule): bool
    {
        foreach ($rule->document->steps as $step) {
            if ($step instanceof CheckStep) {
                return false;
            }
        }

        return true;
    }

    /** It counts toward its rule's limit from now (it passed the rule's first check). */
    public function counts(DateTimeImmutable $at): void
    {
        $this->countedAt ??= $at;
    }

    /**
     * A new run of what the owner chose, its first step due now. It has no rule: it goes by its own
     * snapshot, and never counts toward a limit.
     *
     * @param non-empty-string $id
     */
    public static function chosen(
        string $id,
        Decision $decision,
        int $choice,
        Document $document,
        DateTimeImmutable $at,
        ?string $trace,
    ): self {
        return new self(
            $id,
            $decision->id,
            $decision->question,
            null,
            [
                'kind' => self::DECISION,
                'time' => $at->format(DATE_ATOM),
                'decisionId' => $decision->id,
                'choice' => $decision->choices[$choice]->label ?? '',
                'known' => $decision->known,
            ],
            RunStatus::Running,
            [],
            0,
            [],
            null,
            $at,
            null,
            null,
            $at,
            $document,
            reportFailure: false,
            trace: $trace,
        );
    }

    /** The decision whose answer it carries out; null for a run of a rule. */
    public function decisionId(): ?string
    {
        return ($this->trigger['kind'] ?? null) === self::DECISION ? $this->ruleId : null;
    }

    /**
     * What its steps can refer to: the trigger, the run, the results so far. The steps of an answer
     * refer to what was known when the question was asked.
     */
    public function values(): Values
    {
        $trigger = $this->trigger;
        $steps = [];
        if ($this->decisionId() !== null) {
            $known = is_array($trigger['known'] ?? null) ? $trigger['known'] : [];
            $trigger = $known['trigger'] ?? [];
            $steps = is_array($known['steps'] ?? null) ? $known['steps'] : [];
        }
        foreach ($this->steps as $record) {
            $steps[$record->id] = $record->result;
        }

        return new Values([
            'trigger' => $trigger,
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

    /**
     * Whether it stopped with nothing done: only checks looked at and steps skipped, so what
     * started it was not for its rule.
     */
    public function didNothing(): bool
    {
        if ($this->status !== RunStatus::Stopped) {
            return false;
        }
        foreach ($this->steps as $record) {
            if ($record->status !== StepStatus::Skipped && !in_array($record->kind, ['check', 'stop'], true)) {
                return false;
            }
        }

        return true;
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

    public function uncertain(): void
    {
        $this->dispatch = null;
        $this->status = RunStatus::Uncertain;
        $this->resumeAt = null;
        $this->error = 'The write may have succeeded. Check the recipient before resolving.';
    }

    public function resolve(): void
    {
        $this->error = null;
        $this->unsafe = false;
        $this->resume();
    }

    public function finish(RunStatus $status, DateTimeImmutable $at, ?string $error): void
    {
        $this->dispatch = null;
        $this->status = $status;
        $this->finishedAt = $at;
        $this->error = $error;
        $this->waitingFor = [];
        $this->resumeAt = null;
    }

    /** Whether it is past the run's 7 days. */
    public function tooOld(DateTimeImmutable $now): bool
    {
        return Duration::days($this->lifetime)->after($this->startedAt) <= $now;
    }
}
