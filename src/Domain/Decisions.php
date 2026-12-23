<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use RuntimeException;

/** Where the decisions are kept. It can be down, as a database can: that throws. */
interface Decisions
{
    /** @throws RuntimeException the store is down */
    public function get(string $id): ?Decision;

    /**
     * The one this asker asked under this key.
     *
     * @throws RuntimeException the store is down
     */
    public function asked(string $source, string $key): ?Decision;

    /** @throws RuntimeException the store is down */
    public function save(Decision $decision): void;

    /**
     * Removes the ones that ended before then.
     *
     * @return int how many
     * @throws RuntimeException the store is down
     */
    public function purge(DateTimeImmutable $before): int;
}
