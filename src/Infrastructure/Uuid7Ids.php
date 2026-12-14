<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Domain\Ids;
use Psr\Clock\ClockInterface;

/** New ids as UUIDv7 at the clock's time. */
final readonly class Uuid7Ids implements Ids
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function next(): string
    {
        return Uuid7::at($this->clock->now());
    }
}
