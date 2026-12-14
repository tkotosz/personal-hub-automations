<?php

declare(strict_types=1);

namespace App\Application\AdvanceRuns;

use App\Application\AdvanceRuns\Component\AdvanceDue;
use App\Application\AdvanceRuns\Data\Advanced;
use App\Application\AdvanceRuns\Data\AdvanceRound;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case, every round of the worker: the runs with something to do now taken as far as they go. */
final readonly class AdvanceRuns
{
    /** @return Pipeline<AdvanceRound, Advanced, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(AdvanceRound::class, 'Advance runs')->pipe(AdvanceDue::class);
    }
}
