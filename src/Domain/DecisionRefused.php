<?php

declare(strict_types=1);

namespace App\Domain;

use Turnout\Pipeline\DomainError;

/** What was asked of a decision cannot be done: its code (`NOT_FOUND`, `NOT_OPEN`, `FORBIDDEN`, …) and why. */
final readonly class DecisionRefused implements DomainError
{
    public function __construct(public string $code, public string $message)
    {
    }

    public static function notFound(): self
    {
        return new self('NOT_FOUND', 'No such decision.');
    }

    public static function notOpen(): self
    {
        return new self('NOT_OPEN', 'It was settled already.');
    }
}
