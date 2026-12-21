<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

interface Scheduler
{
    /**
     * @template T
     * @param callable(): T $change
     * @return T
     */
    public function atomic(callable $change): mixed;

    public function plan(string $id, string $kind, ?DateTimeImmutable $due, ?string $warning = null): void;
    public function forget(string $id): void;

    /** @return array<string, DateTimeImmutable> */
    public function due(string $kind, DateTimeImmutable $now): array;

    /** @param array<string,mixed> $event */
    public function receive(array $event, DateTimeImmutable $now): ?int;
    public function cursor(): int;

    /** @return iterable<int,array<string,mixed>> */
    public function since(int $cursor, string $type): iterable;

    public function started(string $rule, string $key): ?string;
    public function remember(Run $run): void;
}
