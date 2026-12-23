<?php

declare(strict_types=1);

namespace App\Application\FindDecision\Data;

/** The query: the decision's id, and the agent that asks for it (null: the owner). */
final readonly class DecisionQuery
{
    public function __construct(public string $id, public ?string $agent)
    {
    }
}
