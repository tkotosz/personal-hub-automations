<?php

declare(strict_types=1);

namespace App\Application\SaveRule;

use App\Application\SaveRule\Component\CheckRule;
use App\Application\SaveRule\Component\KeepRule;
use App\Application\SaveRule\Data\RuleInput;
use App\Domain\InvalidRule;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: a rule written or changed, its name and document checked against the catalog first. */
final readonly class SaveRule
{
    /** @return Pipeline<RuleInput, Rule, InvalidRule|RuleNotFound|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(RuleInput::class, 'Save rule')
            ->pipe(CheckRule::class)
            ->pipe(KeepRule::class);
    }
}
