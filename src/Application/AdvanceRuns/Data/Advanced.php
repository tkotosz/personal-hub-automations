<?php

declare(strict_types=1);

namespace App\Application\AdvanceRuns\Data;

/**
 * How many runs a round took up, and the ones that broke (a store down while saving it: taken up
 * again next round), each `<run id>: <why>`, so one run never holds up the others.
 */
final readonly class Advanced
{
    /** @param list<string> $broken */
    public function __construct(public int $count, public array $broken)
    {
    }
}
