<?php

declare(strict_types=1);

namespace App\Application\DeleteRule\Component;

use App\Application\DeleteRule\Data\RuleToDelete;
use App\Application\Shared\CancelRuns;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use App\Domain\Rules;
use App\Domain\Scheduler;
use Psr\Clock\ClockInterface;

/**
 * The rule's unfinished runs cancelled, then the rule removed; answered as it was. The store can be
 * down: that throws.
 */
final readonly class RemoveRule
{
    public function __construct(
        private Scheduler $scheduler,
        private Rules $rules,
        private CancelRuns $cancel,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RuleToDelete $delete): Rule|RuleNotFound
    {
        return $this->scheduler->atomic(fn () => $this->apply($delete));
    }

    private function apply(RuleToDelete $delete): Rule|RuleNotFound
    {
        $rule = $this->rules->get($delete->id);
        if ($rule === null) {
            return new RuleNotFound($delete->id);
        }
        $this->cancel->cancel($rule->id, 'Its rule was deleted.', $this->clock->now());
        $this->scheduler->forget($rule->id);
        $this->rules->delete($rule->id);

        return $rule;
    }
}
