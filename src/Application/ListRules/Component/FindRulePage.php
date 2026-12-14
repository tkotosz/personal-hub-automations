<?php

declare(strict_types=1);

namespace App\Application\ListRules\Component;

use App\Application\ListRules\Data\RulesQuery;
use App\Application\ListRules\ReadModel\ListedRules;
use App\Application\ListRules\ReadModel\RulePage;

/** The page asked for. The store can be down: that throws. */
final readonly class FindRulePage
{
    public function __construct(private ListedRules $rules)
    {
    }

    public function __invoke(RulesQuery $query): RulePage
    {
        return $this->rules->page($query->first, $query->offset);
    }
}
