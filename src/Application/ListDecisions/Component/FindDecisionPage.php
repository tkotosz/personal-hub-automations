<?php

declare(strict_types=1);

namespace App\Application\ListDecisions\Component;

use App\Application\ListDecisions\Data\DecisionsQuery;
use App\Application\ListDecisions\ReadModel\DecisionPage;
use App\Application\ListDecisions\ReadModel\ListedDecisions;

/** The store can be down: that throws. */
final readonly class FindDecisionPage
{
    public function __construct(private ListedDecisions $decisions)
    {
    }

    public function __invoke(DecisionsQuery $query): DecisionPage
    {
        return $this->decisions->page(
            $query->status,
            $query->agent === null ? null : "agent:$query->agent",
            $query->first,
            $query->offset,
        );
    }
}
