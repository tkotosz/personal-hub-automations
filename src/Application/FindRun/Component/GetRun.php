<?php

declare(strict_types=1);

namespace App\Application\FindRun\Component;

use App\Application\FindRun\Data\RunQuery;
use App\Domain\Run;
use App\Domain\RunNotFound;
use App\Domain\Runs;

/** The run, or that there is none. The store can be down: that throws. */
final readonly class GetRun
{
    public function __construct(private Runs $runs)
    {
    }

    public function __invoke(RunQuery $query): Run|RunNotFound
    {
        return $this->runs->get($query->id) ?? new RunNotFound($query->id);
    }
}
