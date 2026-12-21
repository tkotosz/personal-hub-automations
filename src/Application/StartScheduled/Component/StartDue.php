<?php

declare(strict_types=1);

namespace App\Application\StartScheduled\Component;

use App\Application\Shared\OwnerTimeZone;
use App\Application\Shared\ReminderManager;
use App\Application\Shared\StartRun;
use App\Application\StartScheduled\Data\ScheduleRound;
use App\Application\StartScheduled\Data\Started;
use App\Domain\Rules;
use App\Domain\Scheduler;
use Psr\Clock\ClockInterface;

final readonly class StartDue
{
    public function __construct(
        private Scheduler $scheduler,
        private Rules $rules,
        private ReminderManager $reminders,
        private StartRun $start,
        private OwnerTimeZone $zone,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ScheduleRound $round): Started
    {
        return $this->scheduler->atomic(fn () => $this->apply($round));
    }

    private function apply(ScheduleRound $round): Started
    {
        $now = $this->clock->now();
        $count = 0;
        $this->reminders->due($now);
        $this->scheduler->plan('worker', 'heartbeat', $now);
        foreach ($this->scheduler->due('schedule', $now) as $id => $first) {
            $rule = $this->rules->get($id);
            $timing = $rule?->document->trigger->schedule;
            if ($rule === null || !$rule->enabled || $timing === null) {
                $this->scheduler->forget($id);
                continue;
            }
            [$slots, $next, $warning] = $timing->due($first, $now, $this->zone->zone);
            foreach ($slots as $slot) {
                $values = ['kind' => 'schedule', 'time' => $now->format(DATE_ATOM), 'slot' => $slot->format(DATE_ATOM)];
                if ($this->start->start($rule, 'schedule:' . $slot->getTimestamp(), $values, $now) !== null) {
                    ++$count;
                }
                if ($this->rules->get($id)?->enabled !== true) {
                    break;
                }
            }
            $this->scheduler->plan($id, 'schedule', $this->rules->get($id)?->enabled === true ? $next : null, $warning);
        }
        return new Started($count);
    }
}
