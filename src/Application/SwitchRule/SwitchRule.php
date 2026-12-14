<?php

declare(strict_types=1);

namespace App\Application\SwitchRule;

use App\Application\SwitchRule\Component\SwitchOnOff;
use App\Application\SwitchRule\Data\RuleSwitch;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: a rule turned on (a pause cleared) or off (its waiting runs cancelled). */
final readonly class SwitchRule
{
    /** @return Pipeline<RuleSwitch, Rule, RuleNotFound|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(RuleSwitch::class, 'Switch rule')->pipe(SwitchOnOff::class);
    }
}
