<?php

declare(strict_types=1);

namespace App\Application\ManageReminder\Data;

final readonly class Request
{
    /** @param array<string,mixed> $fields */
    public function __construct(public string $action, public array $fields, public string $source = 'owner')
    {
    }
}
