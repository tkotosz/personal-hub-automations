<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Where a run is: RUNNING (its next step is due now), WAITING (for an event, a delay, or a retry's
 * pause), and the ends: SUCCEEDED (every step done), STOPPED (a check did not hold: quietly),
 * FAILED, CANCELLED (its rule was turned off or deleted), TIMED_OUT (past the run's 7 days).
 */
enum RunStatus: string
{
    case Uncertain = 'UNCERTAIN';
    case Running = 'RUNNING';
    case Waiting = 'WAITING';
    case Succeeded = 'SUCCEEDED';
    case Stopped = 'STOPPED';
    case Failed = 'FAILED';
    case Cancelled = 'CANCELLED';
    case TimedOut = 'TIMED_OUT';

    public function finished(): bool
    {
        return !in_array($this, [self::Running, self::Waiting, self::Uncertain], true);
    }
}
