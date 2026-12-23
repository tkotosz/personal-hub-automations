<?php

declare(strict_types=1);

namespace App\Application\FindDecision;

use App\Application\FindDecision\Component\GetDecision;
use App\Application\FindDecision\Data\DecisionQuery;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: one decision; to an agent only one it asked. */
final readonly class FindDecision
{
    /** @return Pipeline<DecisionQuery, Decision, DecisionRefused|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(DecisionQuery::class, 'Find decision')->pipe(GetDecision::class);
    }
}
