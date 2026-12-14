<?php

declare(strict_types=1);

namespace App\Application\FindRule\Data;

/** The query: a rule's id. */
final readonly class RuleQuery
{
    public function __construct(public string $id)
    {
    }
}
