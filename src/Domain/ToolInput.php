<?php

declare(strict_types=1);

namespace App\Domain;

/** One input of a tool operation: its variable's name, GraphQL type (`ID!`), whether it must be given. */
final readonly class ToolInput
{
    public function __construct(public string $name, public string $type, public bool $required)
    {
    }
}
