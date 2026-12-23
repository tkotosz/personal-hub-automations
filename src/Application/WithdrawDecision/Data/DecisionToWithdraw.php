<?php

declare(strict_types=1);

namespace App\Application\WithdrawDecision\Data;

/** The command: the decision, and the agent that takes it back (null: the owner). */
final readonly class DecisionToWithdraw
{
    public function __construct(public string $id, public ?string $agent)
    {
    }
}
