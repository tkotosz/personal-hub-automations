<?php

declare(strict_types=1);

namespace App\Domain;

use Turnout\Pipeline\DomainError;

/** A rule refused: its name or document has problems, each with where and why. */
final readonly class InvalidRule implements DomainError
{
    /** @param non-empty-list<RuleProblem> $problems */
    public function __construct(public array $problems)
    {
    }
}
