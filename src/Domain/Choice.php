<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * One way to answer a decision: its label and the steps it runs, as they were written (a rule's
 * steps, references and all). No steps: the answer is only kept, for whoever asked to read.
 */
final readonly class Choice
{
    /** @param list<array<string, mixed>> $steps */
    public function __construct(public string $label, public array $steps)
    {
    }

    /** Whether one of its steps may delete, or do what cannot be taken back. */
    public function destructive(): bool
    {
        return array_any($this->steps, static fn (array $step): bool => ($step['allowDestructive'] ?? false) === true);
    }
}
