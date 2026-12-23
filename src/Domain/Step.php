<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * One step of a rule. Each kind is its own class: CallStep, CheckStep, WaitStep, DelayStep,
 * NotifyStep, ActionStep, AskStep. Every step has an id (its name for references, `steps.<id>`) and may have `if`
 * conditions: when they do not all hold, the step is skipped and the run goes on.
 */
interface Step
{
    public string $id { get; }

    /** @var list<Condition> */
    public array $if { get; }
}
