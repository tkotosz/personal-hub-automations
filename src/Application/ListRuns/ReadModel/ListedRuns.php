<?php

declare(strict_types=1);

namespace App\Application\ListRuns\ReadModel;

use App\Domain\RunStatus;
use RuntimeException;

/** The runs as a list, newest first. */
interface ListedRuns
{
    /**
     * @param positive-int $first
     * @param non-negative-int $offset
     * @throws RuntimeException the store is down
     */
    public function page(?string $ruleId, ?RunStatus $status, int $first, int $offset): RunPage;
}
