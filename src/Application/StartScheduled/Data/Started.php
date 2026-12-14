<?php

declare(strict_types=1);

namespace App\Application\StartScheduled\Data;

/** How many rules a round started. */
final readonly class Started
{
    public function __construct(public int $count)
    {
    }
}
