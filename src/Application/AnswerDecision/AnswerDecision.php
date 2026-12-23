<?php

declare(strict_types=1);

namespace App\Application\AnswerDecision;

use App\Application\AnswerDecision\Component\TakeAnswer;
use App\Application\AnswerDecision\Data\Answer;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: the owner answers a decision, and what the choice says is done. */
final readonly class AnswerDecision
{
    /** @return Pipeline<Answer, Decision, DecisionRefused|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Answer::class, 'Answer decision')->pipe(TakeAnswer::class);
    }
}
