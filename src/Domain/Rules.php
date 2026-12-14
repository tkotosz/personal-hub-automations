<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

/** Where the rules are kept. It can be down, as a database can: that throws. */
interface Rules
{
    /** @throws RuntimeException the store is down */
    public function add(Rule $rule): void;

    /** @throws RuntimeException the store is down */
    public function save(Rule $rule): void;

    /** @throws RuntimeException the store is down */
    public function get(string $id): ?Rule;

    /** @throws RuntimeException the store is down */
    public function delete(string $id): void;

    /**
     * The rules that are on and start this way, oldest first.
     *
     * @return list<Rule>
     * @throws RuntimeException the store is down
     */
    public function enabled(TriggerKind $kind): array;
}
