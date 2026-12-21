<?php

declare(strict_types=1);

namespace App\Application\ManageReminder\Data;

final readonly class Result
{
    /** @param list<array<string,mixed>> $items */
    public function __construct(public array $items)
    {
    }
}
