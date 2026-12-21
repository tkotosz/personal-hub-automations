<?php

declare(strict_types=1);

namespace App\Application\Preview\Data;

final readonly class Forecast
{
    /** @param list<string> $times
     * @param list<array<string,mixed>> $decisions
     */
    public function __construct(public array $times, public array $decisions)
    {
    }
}
