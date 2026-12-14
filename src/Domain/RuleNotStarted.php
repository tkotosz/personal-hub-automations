<?php

declare(strict_types=1);

namespace App\Domain;

use Turnout\Pipeline\DomainError;

/** A run by hand that did not start: the rule started too often within the last hour. */
final readonly class RuleNotStarted implements DomainError
{
    public function __construct(public string $reason)
    {
    }
}
