<?php

declare(strict_types=1);

namespace App\Application\SwitchRule\Data;

/** The command: the rule, and on or off. */
final readonly class RuleSwitch
{
    public function __construct(public string $id, public bool $on)
    {
    }
}
