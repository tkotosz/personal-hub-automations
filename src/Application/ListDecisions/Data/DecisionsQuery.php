<?php

declare(strict_types=1);

namespace App\Application\ListDecisions\Data;

use App\Domain\DecisionStatus;

/** The query: the ones in one state (or any), asked by one agent (null: by anyone). */
final readonly class DecisionsQuery
{
    /**
     * @param positive-int $first
     * @param non-negative-int $offset
     */
    public function __construct(
        public ?DecisionStatus $status,
        public ?string $agent,
        public int $first,
        public int $offset,
    ) {
    }
}
