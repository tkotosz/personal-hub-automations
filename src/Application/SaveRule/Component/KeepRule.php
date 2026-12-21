<?php

declare(strict_types=1);

namespace App\Application\SaveRule\Component;

use App\Application\SaveRule\Data\CheckedRule;
use App\Application\Shared\PlanRule;
use App\Domain\Ids;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use App\Domain\Rules;
use App\Domain\Scheduler;
use Psr\Clock\ClockInterface;

/** A new rule kept (on), or an existing one changed (on or off as it was). The store can be down: that throws. */
final readonly class KeepRule
{
    public function __construct(
        private Scheduler $scheduler,
        private PlanRule $planner,
        private Rules $rules,
        private Ids $ids,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(CheckedRule $checked): Rule|RuleNotFound
    {
        return $this->scheduler->atomic(fn () => $this->apply($checked));
    }

    private function apply(CheckedRule $checked): Rule|RuleNotFound
    {
        $now = $this->clock->now();
        $id = $checked->input->id;
        if ($id === null) {
            $rule = new Rule(
                $this->ids->next(),
                $checked->name,
                $checked->document,
                true,
                null,
                $checked->input->notifyOnFailure ?? true,
                $now,
                $now,
            );
            $saved = $this->rules->add($rule);
            if ($saved->id === $rule->id) {
                $this->planner->replace($saved, $now);
            }
            return $saved;
        }
        $rule = $this->rules->get($id);
        if ($rule === null) {
            return new RuleNotFound($id);
        }
        $rule->change(
            $checked->name,
            $checked->document,
            $checked->input->notifyOnFailure ?? $rule->notifyOnFailure,
            $now,
        );
        $this->rules->save($rule);
        $this->planner->replace($rule, $now);

        return $rule;
    }
}
