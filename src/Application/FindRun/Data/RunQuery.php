<?php

declare(strict_types=1);

namespace App\Application\FindRun\Data;

/** The query: a run's id. */
final readonly class RunQuery
{
    public function __construct(public string $id)
    {
    }
}
