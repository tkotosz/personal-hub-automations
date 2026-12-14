<?php

declare(strict_types=1);

namespace App\Application\FindRule;

use App\Application\FindRule\Component\GetRule;
use App\Application\FindRule\Data\RuleQuery;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: one rule. */
final readonly class FindRule
{
    /** @return Pipeline<RuleQuery, Rule, RuleNotFound|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(RuleQuery::class, 'Find rule')->pipe(GetRule::class);
    }
}
