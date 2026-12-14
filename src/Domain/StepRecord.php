<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * What one step of a run did: its inputs (references resolved), its result (a call's `data`, the
 * event a wait saw), its error, how many times it was tried, when it started and ended.
 */
final readonly class StepRecord
{
    public function __construct(
        public string $id,
        public string $kind,
        public StepStatus $status,
        public mixed $inputs,
        public mixed $result,
        public ?string $error,
        public int $attempts,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $finishedAt,
    ) {
    }
}
