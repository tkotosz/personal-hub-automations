<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\Rule;
use App\Domain\Scheduler;
use DateTimeImmutable;

final readonly class PlanRule
{
    public function __construct(private Scheduler $scheduler, private OwnerTimeZone $zone)
    {
    }

    public function replace(Rule $rule, DateTimeImmutable $now): void
    {
        $schedule = $rule->document->trigger->schedule;
        $next = $rule->enabled ? $schedule?->first($now, $this->zone->zone) : null;
        $rule->scheduleWarning = null;
        $rule->nextStart = $next === null ? null : gmdate('Y-m-d\TH:i:s.v\Z', $next->getTimestamp());
        if ($next === null) {
            $this->scheduler->forget($rule->id);
        } else {
            $this->scheduler->plan($rule->id, 'schedule', $next);
        }
    }
}
