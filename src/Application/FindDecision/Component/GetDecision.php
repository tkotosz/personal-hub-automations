<?php

declare(strict_types=1);

namespace App\Application\FindDecision\Component;

use App\Application\FindDecision\Data\DecisionQuery;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use App\Domain\Decisions;

/** The store can be down: that throws. */
final readonly class GetDecision
{
    public function __construct(private Decisions $decisions)
    {
    }

    public function __invoke(DecisionQuery $query): Decision|DecisionRefused
    {
        $decision = $this->decisions->get($query->id);

        return $decision === null || ($query->agent !== null && $decision->source !== "agent:$query->agent")
            ? DecisionRefused::notFound()
            : $decision;
    }
}
