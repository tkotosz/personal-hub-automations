<?php

declare(strict_types=1);

namespace App\Tests\Doubles;

use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Safe\DateTimeImmutable as SafeDateTime;

/** A clock the tests set and move on. */
final class SettableClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now = new SafeDateTime('2026-12-15T08:00:00Z'))
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(DateTimeImmutable $now): void
    {
        $this->now = $now;
    }

    public function later(string $interval): void
    {
        $this->now = $this->now->add(new DateInterval($interval));
    }
}
