<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Where a step of a run is: DONE, SKIPPED (its `if` did not hold), WAITING (for an event, a delay
 * or a retry), STOPPED (a check that did not hold), FAILED.
 */
enum StepStatus: string
{
    case Done = 'DONE';
    case Skipped = 'SKIPPED';
    case Waiting = 'WAITING';
    case Stopped = 'STOPPED';
    case Failed = 'FAILED';
}
