<?php

declare(strict_types=1);

namespace App\Application\AdvanceRuns\Component;

use App\Application\AdvanceRuns\Data\Advanced;
use App\Application\AdvanceRuns\Data\AdvanceRound;
use App\Application\Shared\RunSteps;
use App\Domain\Chain;
use App\Domain\Runs;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * The due runs, oldest first, each taken as far as it goes now, in the trace of what started it; a
 * run that breaks is noted and the others go on. Finding the due runs can fail (the store down):
 * that throws.
 */
final readonly class AdvanceDue
{
    public function __construct(
        private Runs $runs,
        private RunSteps $steps,
        private ClockInterface $clock,
        private Chain $chain,
    ) {
    }

    public function __invoke(AdvanceRound $round): Advanced
    {
        $now = $this->clock->now();
        $due = $this->runs->due($now, $round->limit);
        $broken = [];
        foreach ($due as $run) {
            try {
                $this->chain->within($run->trace, fn () => $this->steps->advance($run, $now));
            } catch (RuntimeException $exception) {
                $broken[] = "$run->id: {$exception->getMessage()}";
            }
        }

        return new Advanced(count($due), $broken);
    }
}
