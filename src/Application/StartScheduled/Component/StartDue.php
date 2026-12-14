<?php

declare(strict_types=1);

namespace App\Application\StartScheduled\Component;

use App\Application\Shared\OwnerTimeZone;
use App\Application\Shared\StartRun;
use App\Application\StartScheduled\Data\ScheduleRound;
use App\Application\StartScheduled\Data\Started;
use App\Domain\Rules;
use App\Domain\TriggerKind;
use Psr\Clock\ClockInterface;

/**
 * The scheduled rules that are on and due this minute in the owner's time zone, started once per
 * slot (`schedule:2026-12-15T06:30`). A minute the worker was down is not made up for. The store
 * can be down: that throws.
 */
final readonly class StartDue
{
    public function __construct(
        private Rules $rules,
        private StartRun $start,
        private OwnerTimeZone $zone,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ScheduleRound $round): Started
    {
        $now = $this->clock->now();
        $local = $now->setTimezone($this->zone->zone);
        $count = 0;
        foreach ($this->rules->enabled(TriggerKind::Schedule) as $rule) {
            $slot = $rule->document->trigger->schedule?->slot($local);
            $values = ['kind' => 'schedule', 'time' => $now->format(DATE_ATOM), 'slot' => $slot];
            if ($slot !== null && $this->start->start($rule, "schedule:$slot", $values, $now) !== null) {
                ++$count;
            }
        }

        return new Started($count);
    }
}
