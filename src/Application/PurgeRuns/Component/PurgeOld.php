<?php

declare(strict_types=1);

namespace App\Application\PurgeRuns\Component;

use App\Application\PurgeRuns\Data\Purged;
use App\Application\PurgeRuns\Data\PurgeRound;
use App\Domain\Decision;
use App\Domain\Decisions;
use App\Domain\Duration;
use App\Domain\Run;
use App\Domain\Runs;
use Psr\Clock\ClockInterface;

/** The runs that ended more than 30 days ago removed, and the decisions that ended more than 90 days ago. The store can be down: that throws. */
final readonly class PurgeOld
{
    public function __construct(private Runs $runs, private Decisions $decisions, private ClockInterface $clock)
    {
    }

    public function __invoke(PurgeRound $round): Purged
    {
        $now = $this->clock->now();

        return new Purged(
            $this->runs->purge(Duration::days(Run::KEEP_DAYS)->before($now))
            + $this->decisions->purge(Duration::days(Decision::KEEP_DAYS)->before($now)),
        );
    }
}
