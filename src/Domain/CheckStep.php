<?php

declare(strict_types=1);

namespace App\Domain;

/** `check`: conditions on what is known so far; when one does not hold, the run stops quietly. */
final readonly class CheckStep implements Step
{
    /**
     * @param list<Condition> $if
     * @param list<Condition> $conditions
     */
    public function __construct(public string $id, public array $if, public array $conditions)
    {
    }
}
