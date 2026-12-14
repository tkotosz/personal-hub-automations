<?php

declare(strict_types=1);

namespace App\Application\ListRuns\ReadModel;

use App\Domain\Run;

/** A page of runs, whether more follow, how many there are. */
final readonly class RunPage
{
    /** @param list<Run> $runs */
    public function __construct(public array $runs, public bool $hasNextPage, public int $totalCount)
    {
    }
}
