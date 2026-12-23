<?php

declare(strict_types=1);

namespace App\Application\AskQuestion\Data;

/** The command: the question as written (an `ask` step's shape) and the agent that asks (never from the input). */
final readonly class AgentQuestion
{
    public function __construct(public mixed $question, public string $agent)
    {
    }
}
