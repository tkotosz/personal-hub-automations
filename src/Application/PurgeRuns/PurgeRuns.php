<?php

declare(strict_types=1);

namespace App\Application\PurgeRuns;

use App\Application\PurgeRuns\Component\PurgeOld;
use App\Application\PurgeRuns\Data\PurgeRound;
use App\Application\PurgeRuns\Data\Purged;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case, once a day: runs that ended more than 30 days ago removed. */
final readonly class PurgeRuns
{
    /** @return Pipeline<PurgeRound, Purged, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(PurgeRound::class, 'Purge runs')->pipe(PurgeOld::class);
    }
}
