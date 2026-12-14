<?php

declare(strict_types=1);

namespace App\Domain;

/** New ids for rules and runs: UUIDv7, ordered by time. */
interface Ids
{
    /** @return non-empty-string */
    public function next(): string;
}
