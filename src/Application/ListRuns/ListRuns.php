<?php

declare(strict_types=1);

namespace App\Application\ListRuns;

use App\Application\ListRuns\Component\FindRunPage;
use App\Application\ListRuns\Data\RunsQuery;
use App\Application\ListRuns\ReadModel\RunPage;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: a page of the runs, newest first, of one rule or all, in one state or any. */
final readonly class ListRuns
{
    /** @return Pipeline<RunsQuery, RunPage, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(RunsQuery::class, 'List runs')->pipe(FindRunPage::class);
    }
}
