<?php

declare(strict_types=1);

namespace App\Application\RunRule\Data;

/** The command: the rule to run now, and its inputs (`trigger.inputs`; for an event rule also `trigger.data`). */
final readonly class HandRun
{
    /** @param array<string, mixed> $inputs */
    public function __construct(public string $id, public array $inputs, public ?string $requestId = null)
    {
    }
}
