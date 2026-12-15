<?php

declare(strict_types=1);

namespace App\Presentation\Cli\Worker;

use Turnout\Console\AnswersQuestions;
use Turnout\Console\Command;
use Turnout\Console\Outcome;
use Turnout\Console\SomethingBroke;
use Turnout\Console\Terminal;
use Turnout\Pipeline\Answer;
use Turnout\Pipeline\Pipeline;

/**
 * `worker:run`: what the `-worker` container runs: rounds of sending the outbox and handling the
 * events waiting, until stopped (Ctrl+C, or SIGTERM: exit code 143). Its rounds are logged, not
 * written: the container's log lines are JSON.
 *
 * @implements AnswersQuestions<WorkerInput>
 */
#[Command('worker:run', 'Sends the outbox and handles waiting events, round after round, until stopped')]
final readonly class WorkerCommand implements AnswersQuestions
{
    /** @return Pipeline<WorkerInput, Outcome, never> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(WorkerInput::class, 'Worker command')
            ->pipe(Work::class)
            ->pipeError(SomethingBroke::class);
    }

    public function answers(Terminal $terminal, object $input): array
    {
        return [Answer::to(Round::class, static fn (Round $round): null => null)];
    }
}
