<?php

declare(strict_types=1);

namespace App\Application\Preview\Data;

final readonly class Sample
{
    /** @param array<string,mixed> $values */
    public function __construct(public mixed $document, public array $values, public bool $dry)
    {
    }
}
