<?php

declare(strict_types=1);

namespace App\Application\SaveRule\Component;

use App\Application\SaveRule\Data\CheckedRule;
use App\Domain\Ids;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use App\Domain\Rules;
use Psr\Clock\ClockInterface;

/** A new rule kept (on), or an existing one changed (on or off as it was). The store can be down: that throws. */
final readonly class KeepRule
{
    public function __construct(private Rules $rules, private Ids $ids, private ClockInterface $clock)
    {
    }

    public function __invoke(CheckedRule $checked): Rule|RuleNotFound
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
            $this->rules->add($rule);

            return $rule;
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

        return $rule;
    }
}
