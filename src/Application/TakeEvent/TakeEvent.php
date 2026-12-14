<?php

declare(strict_types=1);

namespace App\Application\TakeEvent;

use App\Application\TakeEvent\Component\StartAndResume;
use App\Application\TakeEvent\Data\EventArrived;
use App\Application\TakeEvent\Data\Taken;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: an event from the hub starts the rules that are on for its type and ends the waits it matches. */
final readonly class TakeEvent
{
    /** @return Pipeline<EventArrived, Taken, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(EventArrived::class, 'Take event')->pipe(StartAndResume::class);
    }
}
