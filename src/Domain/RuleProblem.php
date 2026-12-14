<?php

declare(strict_types=1);

namespace App\Domain;

/** One reason a rule's document is refused, and where in it (`steps`, `2`, `inputs`, `id`). */
final readonly class RuleProblem
{
    /** @param list<string> $path */
    public function __construct(public array $path, public string $message)
    {
    }
}
