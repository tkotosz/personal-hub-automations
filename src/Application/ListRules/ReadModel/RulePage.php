<?php

declare(strict_types=1);

namespace App\Application\ListRules\ReadModel;

use App\Domain\Rule;

/** A page of rules, whether more follow, how many there are. */
final readonly class RulePage
{
    /** @param list<Rule> $rules */
    public function __construct(public array $rules, public bool $hasNextPage, public int $totalCount)
    {
    }
}
