<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * What a tool operation answered: its `data`, and the userErrors of its payloads (expected
 * problems: a setting refused, a thing not found), each `CODE: message`.
 */
final readonly class CallAnswer
{
    /**
     * @param array<string, mixed> $data
     * @param list<array{code: string, message: string}> $userErrors
     */
    public function __construct(public array $data, public array $userErrors)
    {
    }
}
