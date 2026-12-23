<?php

declare(strict_types=1);

namespace App\Application\ListDecisions\ReadModel;

use App\Domain\DecisionStatus;
use RuntimeException;

/** The decisions as they are listed, newest first. */
interface ListedDecisions
{
    /**
     * @param ?string $source who asked (`agent:<name>`); null for anyone
     * @param positive-int $first
     * @param non-negative-int $offset
     * @throws RuntimeException the store is down
     */
    public function page(?DecisionStatus $status, ?string $source, int $first, int $offset): DecisionPage;
}
