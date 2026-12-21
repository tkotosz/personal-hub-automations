<?php

declare(strict_types=1);

namespace App\Application\SwitchRule\Component;

use App\Application\Shared\CancelRuns;
use App\Application\Shared\PlanRule;
use App\Application\SwitchRule\Data\RuleSwitch;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use App\Domain\Rules;
use App\Domain\Scheduler;
use Psr\Clock\ClockInterface;

/** The rule on or off; off also cancels its runs not finished. The store can be down: that throws. */
final readonly class SwitchOnOff
{
    public function __construct(
        private Scheduler $scheduler,
        private PlanRule $planner,
        private Rules $rules,
        private CancelRuns $cancel,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RuleSwitch $switch): Rule|RuleNotFound
    {
        return $this->scheduler->atomic(fn () => $this->apply($switch));
    }

    private function apply(RuleSwitch $switch): Rule|RuleNotFound
    {
        $rule = $this->rules->get($switch->id);
        if ($rule === null) {
            return new RuleNotFound($switch->id);
        }
        if ($rule->enabled && $switch->on) {
            return $rule;
        }
        $now = $this->clock->now();
        $rule->switch($switch->on, $now);
        $this->rules->save($rule);
        $this->planner->replace($rule, $now);
        if (!$switch->on) {
            $this->cancel->cancel($rule->id, 'Its rule was turned off.', $now);
        }

        return $rule;
    }
}
