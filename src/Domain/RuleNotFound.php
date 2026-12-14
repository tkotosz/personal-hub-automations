<?php

declare(strict_types=1);

namespace App\Domain;

use Turnout\Pipeline\DomainError;

/** No rule has this id (never had, or it was deleted). */
final readonly class RuleNotFound implements DomainError
{
    public function __construct(public string $id)
    {
    }
}
