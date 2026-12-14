<?php

declare(strict_types=1);

namespace App\Application\FindRun;

use App\Application\FindRun\Component\GetRun;
use App\Application\FindRun\Data\RunQuery;
use App\Domain\Run;
use App\Domain\RunNotFound;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: one run, with every step's record. */
final readonly class FindRun
{
    /** @return Pipeline<RunQuery, Run, RunNotFound|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(RunQuery::class, 'Find run')->pipe(GetRun::class);
    }
}
