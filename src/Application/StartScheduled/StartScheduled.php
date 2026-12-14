<?php

declare(strict_types=1);

namespace App\Application\StartScheduled;

use App\Application\StartScheduled\Component\StartDue;
use App\Application\StartScheduled\Data\ScheduleRound;
use App\Application\StartScheduled\Data\Started;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case, every minute: the scheduled rules due this minute started. */
final readonly class StartScheduled
{
    /** @return Pipeline<ScheduleRound, Started, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(ScheduleRound::class, 'Start scheduled rules')->pipe(StartDue::class);
    }
}
