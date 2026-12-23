<?php

declare(strict_types=1);

namespace App\Application\ListDecisions;

use App\Application\ListDecisions\Component\FindDecisionPage;
use App\Application\ListDecisions\Data\DecisionsQuery;
use App\Application\ListDecisions\ReadModel\DecisionPage;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: a page of the decisions, newest first; to an agent only those it asked. */
final readonly class ListDecisions
{
    /** @return Pipeline<DecisionsQuery, DecisionPage, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(DecisionsQuery::class, 'List decisions')->pipe(FindDecisionPage::class);
    }
}
