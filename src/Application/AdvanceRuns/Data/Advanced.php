<?php

declare(strict_types=1);

namespace App\Application\AdvanceRuns\Data;

/** How many runs a round took up. */
final readonly class Advanced
{
    public function __construct(public int $count)
    {
    }
}
