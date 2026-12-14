<?php

declare(strict_types=1);

namespace App\Application\TakeEvent\Data;

/** What an event did: how many rules it started, how many waiting runs it moved on. */
final readonly class Taken
{
    public function __construct(public int $started, public int $resumed)
    {
    }
}
