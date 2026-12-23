<?php

declare(strict_types=1);

namespace App\Application\ListDecisions\ReadModel;

use App\Domain\Decision;

/** A page of the decisions, and how many there are in all. */
final readonly class DecisionPage
{
    /** @param list<Decision> $decisions */
    public function __construct(public array $decisions, public bool $hasNextPage, public int $totalCount)
    {
    }
}
