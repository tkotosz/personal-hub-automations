<?php

declare(strict_types=1);

namespace App\Application\AdvanceRuns\Data;

/** The command: a round of the worker, at most this many runs. */
final readonly class AdvanceRound
{
    /** @param positive-int $limit */
    public function __construct(public int $limit)
    {
    }
}
