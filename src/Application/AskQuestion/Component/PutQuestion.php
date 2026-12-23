<?php

declare(strict_types=1);

namespace App\Application\AskQuestion\Component;

use App\Application\AskQuestion\Data\AgentQuestion;
use App\Application\Shared\DecisionDesk;
use App\Domain\Catalog;
use App\Domain\Decision;
use App\Domain\DocumentCheck;
use App\Domain\InvalidRule;
use App\Domain\Scheduler;

/** The question checked against the catalog, as a rule is, then asked. A store can be down: that throws. */
final readonly class PutQuestion
{
    public function __construct(private Catalog $catalog, private Scheduler $scheduler, private DecisionDesk $desk)
    {
    }

    public function __invoke(AgentQuestion $asked): Decision|InvalidRule
    {
        $question = DocumentCheck::question($asked->question, $this->catalog);

        return $question instanceof InvalidRule
            ? $question
            : $this->scheduler->atomic(fn (): Decision => $this->desk->fromAgent($question, $asked->agent));
    }
}
