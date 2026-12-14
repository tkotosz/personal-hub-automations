<?php

declare(strict_types=1);

namespace App\Application\DeleteRule\Data;

/** The command: the rule to delete. */
final readonly class RuleToDelete
{
    public function __construct(public string $id)
    {
    }
}
