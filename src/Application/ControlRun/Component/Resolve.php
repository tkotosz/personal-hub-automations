<?php

declare(strict_types=1);

namespace App\Application\ControlRun\Component;

use App\Application\ControlRun\Data\Decision;
use App\Domain\Announcements;
use App\Domain\InvalidRule;
use App\Domain\Privacy;
use App\Domain\RuleProblem;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\RunStatus;
use App\Domain\Scheduler;
use App\Domain\StepRecord;
use App\Domain\StepStatus;
use Psr\Clock\ClockInterface;

final readonly class Resolve
{
    public function __construct(
        private Scheduler $scheduler,
        private Runs $runs,
        private ClockInterface $clock,
        private Announcements $events
    ) {
    }

    public function __invoke(Decision $decision): Run|InvalidRule
    {
        return $this->scheduler->atomic(fn () => $this->apply($decision));
    }

    private function apply(Decision $decision): Run|InvalidRule
    {
        $run = $this->runs->get($decision->id);
        $now = $this->clock->now();
        if (
            $run === null || $run->status->finished()
            || !in_array($decision->action, ['ACCEPT', 'RETRY', 'CANCEL'], true)
            || ($decision->action !== 'CANCEL' && $run->status !== RunStatus::Uncertain)
        ) {
            return new InvalidRule([new RuleProblem(['id'], 'This run cannot take that decision.')]);
        }
        if ($decision->action === 'CANCEL') {
            $run->finish(RunStatus::Cancelled, $now, 'Cancelled by owner.');
            $this->events->finished($run);
        } else {
            $run->resolve();
            if ($decision->action === 'ACCEPT' && $run->steps !== []) {
                $last = $run->steps[array_key_last($run->steps)];
                $result = is_array($decision->result) ? Privacy::clean($decision->result) : null;
                $run->keep(new StepRecord(
                    $last->id,
                    'call',
                    StepStatus::Done,
                    $last->inputs,
                    $result,
                    null,
                    $last->attempts,
                    $last->startedAt,
                    $now
                ));
                $run->moveOn();
            }
        }
        $this->runs->save($run);
        return $run;
    }
}
