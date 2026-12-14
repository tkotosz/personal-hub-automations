<?php

declare(strict_types=1);

namespace App\Application\FindRule\Component;

use App\Application\FindRule\Data\RuleQuery;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use App\Domain\Rules;

/** The rule, or that there is none. The store can be down: that throws. */
final readonly class GetRule
{
    public function __construct(private Rules $rules)
    {
    }

    public function __invoke(RuleQuery $query): Rule|RuleNotFound
    {
        return $this->rules->get($query->id) ?? new RuleNotFound($query->id);
    }
}
