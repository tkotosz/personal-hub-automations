<?php

declare(strict_types=1);

namespace App\Application\PurgeRuns\Data;

/** How many runs the purge removed. */
final readonly class Purged
{
    public function __construct(public int $count)
    {
    }
}
