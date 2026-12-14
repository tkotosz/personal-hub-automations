<?php

declare(strict_types=1);

namespace App\Application\ListRules\Data;

/** The query: how many rules, after how many. */
final readonly class RulesQuery
{
    /**
     * @param positive-int $first
     * @param non-negative-int $offset
     */
    public function __construct(public int $first, public int $offset)
    {
    }
}
