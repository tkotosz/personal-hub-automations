<?php

declare(strict_types=1);

namespace App\Application\AskQuestion;

use App\Application\AskQuestion\Component\PutQuestion;
use App\Application\AskQuestion\Data\AgentQuestion;
use App\Domain\Decision;
use App\Domain\InvalidRule;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: an agent asks the owner to decide something, each choice with the steps it runs. */
final readonly class AskQuestion
{
    /** @return Pipeline<AgentQuestion, Decision, InvalidRule|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(AgentQuestion::class, 'Ask question')->pipe(PutQuestion::class);
    }
}
