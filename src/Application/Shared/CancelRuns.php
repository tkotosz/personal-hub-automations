<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\Announcements;
use App\Domain\Runs;
use App\Domain\RunStatus;
use DateTimeImmutable;
use RuntimeException;

/** A rule's runs not finished yet, ended as cancelled (its rule turned off or deleted). */
final readonly class CancelRuns
{
    public function __construct(private Runs $runs, private Announcements $announcements)
    {
    }

    /** @throws RuntimeException a store is down */
    public function cancel(string $ruleId, string $why, DateTimeImmutable $now): void
    {
        foreach ($this->runs->unfinished($ruleId) as $run) {
            $run->finish(RunStatus::Cancelled, $now, $why);
            $this->runs->save($run);
            $this->announcements->finished($run);
        }
    }
}
