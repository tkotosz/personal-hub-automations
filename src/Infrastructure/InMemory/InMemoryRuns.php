<?php

declare(strict_types=1);

namespace App\Infrastructure\InMemory;

use App\Application\ListRuns\ReadModel\ListedRuns;
use App\Application\ListRuns\ReadModel\RunPage;
use App\Domain\Duration;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\RunStatus;
use App\Domain\WaitFor;
use DateTimeImmutable;

/** The runs in memory: for the application tests. Kept as copies, as a database would. */
final class InMemoryRuns implements Runs, ListedRuns
{
    /** @var array<string, Run> by id */
    private array $runs = [];

    public function start(Run $run): bool
    {
        foreach ($this->runs as $kept) {
            if ($run->startKey !== null && $kept->ruleId === $run->ruleId && $kept->startKey === $run->startKey) {
                return false;
            }
        }
        $this->runs[$run->id] = clone $run;

        return true;
    }

    public function save(Run $run): void
    {
        if (isset($this->runs[$run->id])) {
            $this->runs[$run->id] = clone $run;
        }
    }

    public function get(string $id): ?Run
    {
        return isset($this->runs[$id]) ? clone $this->runs[$id] : null;
    }

    public function due(DateTimeImmutable $now, int $limit): array
    {
        $old = Duration::days(Run::MAX_DAYS)->before($now);

        return array_slice(
            $this->matching(static fn (Run $run): bool => $run->status === RunStatus::Running
                || ($run->status === RunStatus::Waiting
                    && (($run->resumeAt !== null && $run->resumeAt <= $now) || $run->startedAt <= $old))),
            0,
            max(1, $limit),
        );
    }

    public function waitingFor(string $type): array
    {
        return $this->matching(static fn (Run $run): bool => $run->status === RunStatus::Waiting
            && array_filter($run->waitingFor, static fn (WaitFor $wait): bool => $wait->event === $type) !== []);
    }

    public function countedSince(string $ruleId, DateTimeImmutable $since): int
    {
        return count($this->matching(
            static fn (Run $run): bool => $run->ruleId === $ruleId
                && $run->countedAt !== null
                && $run->countedAt >= $since,
        ));
    }

    public function unfinished(string $ruleId): array
    {
        return $this->matching(static fn (Run $run): bool => $run->ruleId === $ruleId && !$run->status->finished());
    }

    public function purge(DateTimeImmutable $before): int
    {
        $old = array_filter(
            $this->runs,
            static fn (Run $run): bool => $run->finishedAt !== null && $run->finishedAt < $before,
        );
        $this->runs = array_diff_key($this->runs, $old);

        return count($old);
    }

    public function page(?string $ruleId, ?RunStatus $status, int $first, int $offset): RunPage
    {
        $runs = array_reverse($this->matching(
            static fn (Run $run): bool => ($ruleId === null || $run->ruleId === $ruleId)
                && ($status === null || $run->status === $status),
        ));

        return new RunPage(array_slice($runs, $offset, $first), count($runs) > $offset + $first, count($runs));
    }

    /**
     * @param callable(Run): bool $keep
     * @return list<Run>
     */
    private function matching(callable $keep): array
    {
        $runs = array_values(array_map(static fn (Run $run): Run => clone $run, array_filter($this->runs, $keep)));
        usort($runs, static fn (Run $a, Run $b): int => [$a->startedAt, $a->id] <=> [$b->startedAt, $b->id]);

        return $runs;
    }
}
