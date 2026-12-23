<?php

declare(strict_types=1);

namespace App\Application\WithdrawDecision\Component;

use App\Application\Shared\DecisionDesk;
use App\Application\WithdrawDecision\Data\DecisionToWithdraw;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use App\Domain\Scheduler;

/** An agent takes back only what it asked itself. A store can be down: that throws. */
final readonly class TakeBack
{
    public function __construct(private Scheduler $scheduler, private DecisionDesk $desk)
    {
    }

    public function __invoke(DecisionToWithdraw $decision): Decision|DecisionRefused
    {
        return $this->scheduler->atomic(fn (): Decision|DecisionRefused => $this->desk->withdraw(
            $decision->id,
            $decision->agent === null ? null : "agent:$decision->agent",
        ));
    }
}
