<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\Announcements;
use App\Domain\CallStep;
use App\Domain\Catalog;
use App\Domain\CheckStep;
use App\Domain\DelayStep;
use App\Domain\Duration;
use App\Domain\Notification;
use App\Domain\NotifyStep;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\RunStatus;
use App\Domain\Services;
use App\Domain\Step;
use App\Domain\StepRecord;
use App\Domain\StepStatus;
use App\Domain\Urgency;
use App\Domain\WaitFor;
use App\Domain\WaitStep;
use DateTimeImmutable;
use RuntimeException;

use function Safe\json_encode;

/**
 * A run taken as far as it can go now: step after step until one has to wait (an event, a delay, a
 * retry's pause) or the run ends. The run is saved after every step, so a restart goes on from
 * the step at hand. A call that could not be run is tried again after 1, 5 and 25 minutes, then
 * the run fails, and so is one refused only with userErrors the step retries (`retryErrors`); any
 * other userError fails it at once (unless the step accepts its code). A run that
 * fails or times out notifies the owner when its rule says so (on by default); every end is
 * announced (`automations.run.finished`). A run that passes its rule's first check counts toward
 * the rule's limit then (RuleLimit): a rule past it pauses itself, and the run is cancelled.
 */
final readonly class RunSteps
{
    /** the pauses before the tries after the first, in seconds */
    public const array RETRY_PAUSES = [60, 300, 1500];

    public function __construct(
        private Rules $rules,
        private Runs $runs,
        private Catalog $catalog,
        private Services $services,
        private Announcements $announcements,
        private RuleLimit $limit,
    ) {
    }

    /** @throws RuntimeException a store is down (the run is taken up again in a later round) */
    public function advance(Run $run, DateTimeImmutable $now): void
    {
        $rule = $this->rules->get($run->ruleId);
        if ($rule === null) {
            $this->end($run, null, RunStatus::Cancelled, $now, 'Its rule was deleted.');

            return;
        }
        if ($run->tooOld($now)) {
            $this->end($run, $rule, RunStatus::TimedOut, $now, 'Stopped after ' . Run::MAX_DAYS . ' days.');

            return;
        }
        while (!$run->status->finished()) {
            $step = $rule->document->steps[$run->next] ?? null;
            if ($step === null) {
                $this->end($run, $rule, RunStatus::Succeeded, $now, null);

                return;
            }
            if ($run->status === RunStatus::Waiting) {
                if (!$this->waitOver($run, $rule, $step, $now)) {
                    return;
                }
                // the wait is over: the next step is due (or, for a retry, the same one again)
                continue;
            }
            $this->step($run, $rule, $step, $now);
            $this->runs->save($run);
        }
    }

    /**
     * An event arrived that the run may be waiting for: when it matches, the wait is over and
     * the event is the step's result.
     *
     * @param array<string, mixed> $event
     * @return bool whether it matched
     * @throws RuntimeException a store is down
     */
    public function eventArrived(Run $run, array $event, DateTimeImmutable $now): bool
    {
        $values = $run->values();
        $matched = array_filter($run->waitingFor, static fn (WaitFor $wait): bool => $wait->matches($event, $values));
        $record = $run->steps === [] ? null : $run->steps[array_key_last($run->steps)];
        if ($matched === [] || $record === null) {
            return false;
        }
        $run->keep(self::with($record, StepStatus::Done, $event, null, $now));
        $run->moveOn();
        $this->runs->save($run);

        return true;
    }

    /** Whether the run's wait is over and the step at hand can go on (or the run ended). */
    private function waitOver(Run $run, Rule $rule, Step $step, DateTimeImmutable $now): bool
    {
        if ($run->resumeAt === null || $run->resumeAt > $now) {
            return false;
        }
        $record = $run->record($step->id);
        if ($step instanceof WaitStep) {
            if ($record !== null) {
                $run->keep(self::with($record, StepStatus::Failed, null, 'No matching event within '
                    . $step->timeout->asString() . '.', $now));
            }
            $this->end($run, $rule, RunStatus::Failed, $now, "Step $step->id: no matching event within "
                . $step->timeout->asString() . '.');

            return false;
        }
        if ($step instanceof DelayStep && $record !== null) {
            $run->keep(self::with($record, StepStatus::Done, null, null, $now));
            $run->moveOn();
            $this->runs->save($run);

            return true;
        }
        // a call's retry is due: the step runs again
        $run->resume();

        return true;
    }

    private function step(Run $run, Rule $rule, Step $step, DateTimeImmutable $now): void
    {
        $values = $run->values();
        $kind = self::kind($step);
        if (!$values->hold($step->if, $now)) {
            $run->keep(new StepRecord($step->id, $kind, StepStatus::Skipped, null, null, null, 0, $now, $now));
            $run->moveOn();

            return;
        }
        match (true) {
            $step instanceof CheckStep => $this->check($run, $rule, $step, $now),
            $step instanceof NotifyStep => $this->notify($run, $rule, $step, $now),
            $step instanceof DelayStep => $this->delay($run, $step, $now),
            $step instanceof WaitStep => $this->wait($run, $step, $now),
            $step instanceof CallStep => $this->call($run, $rule, $step, $now),
            default => throw new RuntimeException("A step of an unknown kind: $kind"),
        };
    }

    private function check(Run $run, Rule $rule, CheckStep $step, DateTimeImmutable $now): void
    {
        $holds = $run->values()->hold($step->conditions, $now);
        $run->keep(new StepRecord(
            $step->id,
            'check',
            $holds ? StepStatus::Done : StepStatus::Stopped,
            null,
            $holds,
            null,
            1,
            $now,
            $now,
        ));
        // A daily batch can contain more than twenty distinct matches. A keyed, notify-only
        // rule on incoming items cannot generate another incoming item or call a service.
        $steps = $rule->document->steps;
        $keyedBatch = $rule->document->trigger->event === 'sync.item.received'
            && count($steps) === 2 && $steps[1] instanceof NotifyStep && $steps[1]->oncePer !== null;
        if ($holds && $run->countedAt === null && !$keyedBatch) {
            // past the rule's first check: the run counts toward its limit now, unless the rule
            // reached it (then it pauses itself, and this run goes no further)
            if ($this->limit->reached($rule, $now)) {
                $this->end($run, $rule, RunStatus::Cancelled, $now, 'Its rule paused itself: it ran '
                    . Run::MAX_STARTS_PER_HOUR . ' times within an hour.');

                return;
            }
            $run->counts($now);
        }
        if ($holds) {
            $run->moveOn();
        } else {
            $this->end($run, $rule, RunStatus::Stopped, $now, null);
        }
    }

    private function notify(Run $run, Rule $rule, NotifyStep $step, DateTimeImmutable $now): void
    {
        $values = $run->values();
        $notification = new Notification(
            $run->id,
            "run:{$run->id}:{$step->id}",
            self::text($values->resolve($step->title)) ?? '',
            self::text($values->resolve($step->text)),
            self::text($values->resolve($step->link)),
            $step->urgency,
        );
        if ($step->oncePer !== null && $run->startKey !== null) {
            $key = $values->resolve($step->oncePer);
            if ((!is_string($key) && !is_int($key)) || trim((string) $key) === '' || strlen((string) $key) > 512) {
                $this->end($run, $rule, RunStatus::Failed, $now, 'Missing or invalid oncePer key.');
                return;
            }
            if (!$this->announcements->notifyPer($rule->id, (string) $key, $notification)) {
                $run->keep(new StepRecord($step->id, 'notify', StepStatus::Skipped, null, null, null, 0, $now, $now));
                $run->moveOn();
                return;
            }
        } elseif ($step->once && $run->startKey !== null) {
            if (!$this->announcements->notifyOnce($rule->id, $notification, $now)) {
                $this->end($run, $rule, RunStatus::Cancelled, $now, 'Its rule was turned off.');

                return;
            }
        } else {
            $this->announcements->notify($notification);
        }
        $run->keep(new StepRecord(
            $step->id,
            'notify',
            StepStatus::Done,
            $notification->data(),
            null,
            null,
            1,
            $now,
            $now,
        ));
        $run->moveOn();
    }

    private function delay(Run $run, DelayStep $step, DateTimeImmutable $now): void
    {
        $until = $step->duration->after($now);
        $run->keep(new StepRecord(
            $step->id,
            'delay',
            StepStatus::Waiting,
            ['until' => $until->format(DATE_ATOM)],
            null,
            null,
            1,
            $now,
            null,
        ));
        $run->wait([], $until);
    }

    private function wait(Run $run, WaitStep $step, DateTimeImmutable $now): void
    {
        $values = $run->values();
        $events = array_map(
            static fn (WaitFor $wait): WaitFor => new WaitFor($wait->event, self::map($values->resolve($wait->match))),
            $step->events,
        );
        $run->keep(new StepRecord(
            $step->id,
            'wait',
            StepStatus::Waiting,
            array_map(static fn (WaitFor $wait): array => ['event' => $wait->event, 'match' => $wait->match], $events),
            null,
            null,
            1,
            $now,
            null,
        ));
        $run->wait($events, $step->timeout->after($now));
    }

    private function call(Run $run, Rule $rule, CallStep $step, DateTimeImmutable $now): void
    {
        $inputs = self::map($run->values()->resolve($step->inputs));
        $before = $run->record($step->id);
        $attempts = ($before === null ? 0 : $before->attempts) + 1;
        $started = $before === null ? $now : $before->startedAt;
        try {
            // a tool missing may come back (its service restarting while the catalog is collected)
            $tool = $this->catalog->tool($step->tool)
                ?? throw new RuntimeException("No service offers the tool {$step->tool} now.");
        } catch (RuntimeException $exception) {
            $this->retryOrFail($run, $rule, $step, $inputs, $attempts, $started, $now, $exception->getMessage());

            return;
        }
        if ($tool->destructive && !$step->allowDestructive) {
            $problem = "{$step->tool} is destructive and the step does not allow it.";
            $run->keep(new StepRecord(
                $step->id,
                'call',
                StepStatus::Failed,
                $inputs,
                null,
                $problem,
                $attempts,
                $started,
                $now,
            ));
            $this->end($run, $rule, RunStatus::Failed, $now, "Step $step->id: $problem");

            return;
        }
        try {
            $answer = $this->services->call($tool, $inputs);
        } catch (RuntimeException $exception) {
            $this->retryOrFail($run, $rule, $step, $inputs, $attempts, $started, $now, $exception->getMessage());

            return;
        }
        $refused = array_values(array_filter(
            $answer->userErrors,
            static fn (array $error): bool => !in_array($error['code'], $step->acceptErrors, true),
        ));
        if ($refused !== []) {
            $error = implode('; ', array_map(
                static fn (array $e): string => "{$e['code']}: {$e['message']}",
                $refused,
            ));
            $retried = array_filter(
                $refused,
                static fn (array $e): bool => in_array($e['code'], $step->retryErrors, true),
            );
            if (count($retried) === count($refused)) {
                $this->retryOrFail($run, $rule, $step, $inputs, $attempts, $started, $now, $error);

                return;
            }
            $run->keep(new StepRecord(
                $step->id,
                'call',
                StepStatus::Failed,
                $inputs,
                $answer->data,
                $error,
                $attempts,
                $started,
                $now,
            ));
            $this->end($run, $rule, RunStatus::Failed, $now, "Step $step->id: $error");

            return;
        }
        $run->keep(new StepRecord(
            $step->id,
            'call',
            StepStatus::Done,
            $inputs,
            $answer->data,
            null,
            $attempts,
            $started,
            $now,
        ));
        $run->moveOn();
    }

    /**
     * A call that could not be run, or was refused with a code the step retries: tried again after
     * its pause, or, after the last, the run fails.
     *
     * @param array<string, mixed> $inputs
     */
    private function retryOrFail(
        Run $run,
        Rule $rule,
        CallStep $step,
        array $inputs,
        int $attempts,
        DateTimeImmutable $started,
        DateTimeImmutable $now,
        string $error,
    ): void {
        $pause = self::RETRY_PAUSES[$attempts - 1] ?? null;
        $done = $pause === null;
        $run->keep(new StepRecord(
            $step->id,
            'call',
            $done ? StepStatus::Failed : StepStatus::Waiting,
            $inputs,
            null,
            $error,
            $attempts,
            $started,
            $done ? $now : null,
        ));
        if ($pause === null) {
            $this->end($run, $rule, RunStatus::Failed, $now, "Step $step->id failed $attempts times: $error");
        } else {
            $run->wait([], Duration::seconds($pause)->after($now));
        }
    }

    /** The run ended: saved, announced, and the owner notified of a failure when the rule says so. */
    private function end(Run $run, ?Rule $rule, RunStatus $status, DateTimeImmutable $now, ?string $error): void
    {
        $run->finish($status, $now, $error);
        $this->runs->save($run);
        $this->announcements->finished($run);
        if (in_array($status, [RunStatus::Failed, RunStatus::TimedOut], true) && $rule?->notifyOnFailure === true) {
            $this->announcements->notify(new Notification(
                $run->id,
                "run-failed:{$run->id}",
                'Automation failed',
                "$run->ruleName: $error",
                "/automations?run={$run->id}",
                Urgency::Normal,
            ));
        }
    }

    private static function with(
        StepRecord $record,
        StepStatus $status,
        mixed $result,
        ?string $error,
        DateTimeImmutable $now,
    ): StepRecord {
        return new StepRecord(
            $record->id,
            $record->kind,
            $status,
            $record->inputs,
            $result,
            $error,
            $record->attempts,
            $record->startedAt,
            $now,
        );
    }

    private static function kind(Step $step): string
    {
        return match (true) {
            $step instanceof CallStep => 'call',
            $step instanceof CheckStep => 'check',
            $step instanceof WaitStep => 'wait',
            $step instanceof DelayStep => 'delay',
            default => 'notify',
        };
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        $map = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_scalar($value) => (string) $value,
            default => json_encode($value),
        };
    }
}
