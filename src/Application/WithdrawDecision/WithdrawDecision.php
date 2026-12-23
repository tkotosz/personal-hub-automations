<?php

declare(strict_types=1);

namespace App\Application\WithdrawDecision;

use App\Application\WithdrawDecision\Component\TakeBack;
use App\Application\WithdrawDecision\Data\DecisionToWithdraw;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: a decision that no longer matters is taken back, by the owner or the agent that asked. */
final readonly class WithdrawDecision
{
    /** @return Pipeline<DecisionToWithdraw, Decision, DecisionRefused|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(DecisionToWithdraw::class, 'Withdraw decision')->pipe(TakeBack::class);
    }
}
