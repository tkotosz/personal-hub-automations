<?php

declare(strict_types=1);

namespace App\Application\AdvanceRuns\Component;

use App\Application\AdvanceRuns\Data\Advanced;
use App\Application\AdvanceRuns\Data\AdvanceRound;
use App\Application\Shared\RunSteps;
use App\Domain\Runs;
use Psr\Clock\ClockInterface;

/** The due runs, oldest first, each taken as far as it goes now. The store can be down: that throws. */
final readonly class AdvanceDue
{
    public function __construct(private Runs $runs, private RunSteps $steps, private ClockInterface $clock)
    {
    }

    public function __invoke(AdvanceRound $round): Advanced
    {
        $now = $this->clock->now();
        $due = $this->runs->due($now, $round->limit);
        foreach ($due as $run) {
            $this->steps->advance($run, $now);
        }

        return new Advanced(count($due));
    }
}
