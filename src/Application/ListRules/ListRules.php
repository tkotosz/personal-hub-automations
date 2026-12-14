<?php

declare(strict_types=1);

namespace App\Application\ListRules;

use App\Application\ListRules\Component\FindRulePage;
use App\Application\ListRules\Data\RulesQuery;
use App\Application\ListRules\ReadModel\RulePage;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: a page of the rules, by name. */
final readonly class ListRules
{
    /** @return Pipeline<RulesQuery, RulePage, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(RulesQuery::class, 'List rules')->pipe(FindRulePage::class);
    }
}
