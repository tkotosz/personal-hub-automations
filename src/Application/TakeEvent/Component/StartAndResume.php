<?php

declare(strict_types=1);

namespace App\Application\TakeEvent\Component;

use App\Application\Shared\RunSteps;
use App\Application\Shared\StartRun;
use App\Application\TakeEvent\Data\EventArrived;
use App\Application\TakeEvent\Data\Taken;
use App\Domain\Rules;
use App\Domain\Runs;
use App\Domain\TriggerKind;
use Psr\Clock\ClockInterface;

/**
 * The rules that are on and start on the event's type, started (once per event: its id is the
 * start key); the runs waiting for an event of its type and matching it, moved on. Their steps are
 * taken up by the worker after this. A rule never starts on the end of one of its own runs
 * (`automations.run.finished` with its id), or it would start again after every run. The store can
 * be down: that throws (the event is tried again).
 */
final readonly class StartAndResume
{
    public function __construct(
        private Rules $rules,
        private Runs $runs,
        private StartRun $start,
        private RunSteps $steps,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(EventArrived $event): Taken
    {
        $now = $this->clock->now();
        $started = 0;
        foreach ($this->rules->enabled(TriggerKind::Event) as $rule) {
            if (self::itsOwnEnd($rule->id, $event)) {
                continue;
            }
            if (
                $rule->document->trigger->event === $event->type
                && $this->start->start($rule, "event:{$event->id}", $event->values(), $now) !== null
            ) {
                ++$started;
            }
        }
        $resumed = 0;
        foreach ($this->runs->waitingFor($event->type) as $run) {
            if ($this->steps->eventArrived($run, $event->values(), $now)) {
                ++$resumed;
            }
        }

        return new Taken($started, $resumed);
    }

    /** Whether the event is the end of one of the rule's own runs: a rule never starts on those. */
    private static function itsOwnEnd(string $ruleId, EventArrived $event): bool
    {
        return $event->type === 'automations.run.finished'
            && is_array($event->data)
            && ($event->data['ruleId'] ?? null) === $ruleId;
    }
}
