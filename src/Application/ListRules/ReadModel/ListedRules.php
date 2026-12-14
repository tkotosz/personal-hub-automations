<?php

declare(strict_types=1);

namespace App\Application\ListRules\ReadModel;

use RuntimeException;

/** The rules as a list. */
interface ListedRules
{
    /**
     * @param positive-int $first
     * @param non-negative-int $offset
     * @throws RuntimeException the store is down
     */
    public function page(int $first, int $offset): RulePage;
}
