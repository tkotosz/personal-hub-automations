<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use RuntimeException;

/** Where the runs are kept. It can be down, as a database can: that throws. */
interface Runs
{
    /**
     * Keeps a new run, unless its rule already has one with the same start key (the same event,
     * the same schedule slot): a rule starts at most once for each.
     *
     * @return bool whether it was kept
     * @throws RuntimeException the store is down
     */
    public function start(Run $run): bool;

    /** @throws RuntimeException the store is down */
    public function save(Run $run): void;

    /** @throws RuntimeException the store is down */
    public function get(string $id): ?Run;

    /**
     * The runs with something to do now, oldest first: RUNNING ones, WAITING ones whose time has
     * come (a delay over, a retry due, a wait timed out), and unfinished ones past the 7 days.
     *
     * @return list<Run>
     * @throws RuntimeException the store is down
     */
    public function due(DateTimeImmutable $now, int $limit): array;

    /**
     * The runs waiting for an event of this type.
     *
     * @return list<Run>
     * @throws RuntimeException the store is down
     */
    public function waitingFor(string $type): array;

    /**
     * How many of the rule's runs counted since then (the rule's `maxRunsPerHour`, 20 by default: past the rule's
     * first check, or from the start when it has none).
     *
     * @throws RuntimeException the store is down
     */
    public function countedSince(string $ruleId, DateTimeImmutable $since): int;

    /**
     * The rule's runs not finished yet.
     *
     * @return list<Run>
     * @throws RuntimeException the store is down
     */
    public function unfinished(string $ruleId): array;

    /**
     * Removes the runs that finished before then.
     *
     * @return int how many
     * @throws RuntimeException the store is down
     */
    public function purge(DateTimeImmutable $before): int;
}
