<?php

declare(strict_types=1);

namespace App\Domain;

use Turnout\Pipeline\DomainError;

/** No run has this id (never had, or it was purged 30 days after it ended). */
final readonly class RunNotFound implements DomainError
{
    public function __construct(public string $id)
    {
    }
}
