<?php

declare(strict_types=1);

namespace App\Domain;

/** `delay`: the run waits this long (two days), then goes on. */
final readonly class DelayStep implements Step
{
    /** @param list<Condition> $if */
    public function __construct(public string $id, public array $if, public Duration $duration)
    {
    }
}
