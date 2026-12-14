<?php

declare(strict_types=1);

namespace App\Application\ListRuns\Data;

use App\Domain\RunStatus;

/** The query: whose runs (null: every rule's), in which state (null: any), how many after how many. */
final readonly class RunsQuery
{
    /**
     * @param positive-int $first
     * @param non-negative-int $offset
     */
    public function __construct(
        public ?string $ruleId,
        public ?RunStatus $status,
        public int $first,
        public int $offset,
    ) {
    }
}
