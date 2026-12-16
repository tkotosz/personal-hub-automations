<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * `call`: one of the services' tool operations, with inputs (literal values or references). Its
 * result is the operation's `data`. A destructive operation runs only when the step allows it;
 * userErrors with a code in `acceptErrors` count as done (a video already deleted); ones with a code
 * in `retryErrors` are tried again like a call that could not be run (a file not synced yet).
 */
final readonly class CallStep implements Step
{
    /**
     * @param list<Condition> $if
     * @param array<string, mixed> $inputs
     * @param list<string> $acceptErrors
     * @param list<string> $retryErrors
     */
    public function __construct(
        public string $id,
        public array $if,
        public string $tool,
        public array $inputs,
        public bool $allowDestructive,
        public array $acceptErrors,
        public array $retryErrors,
    ) {
    }
}
