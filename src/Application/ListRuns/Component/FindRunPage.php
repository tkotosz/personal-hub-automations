<?php

declare(strict_types=1);

namespace App\Application\ListRuns\Component;

use App\Application\ListRuns\Data\RunsQuery;
use App\Application\ListRuns\ReadModel\ListedRuns;
use App\Application\ListRuns\ReadModel\RunPage;

/** The page asked for. The store can be down: that throws. */
final readonly class FindRunPage
{
    public function __construct(private ListedRuns $runs)
    {
    }

    public function __invoke(RunsQuery $query): RunPage
    {
        return $this->runs->page($query->ruleId, $query->status, $query->first, $query->offset);
    }
}
