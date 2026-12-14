<?php

declare(strict_types=1);

namespace App\Application\DeleteRule;

use App\Application\DeleteRule\Component\RemoveRule;
use App\Application\DeleteRule\Data\RuleToDelete;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: a rule deleted for good, its unfinished runs cancelled (its runs stay for their 30 days). */
final readonly class DeleteRule
{
    /** @return Pipeline<RuleToDelete, Rule, RuleNotFound|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(RuleToDelete::class, 'Delete rule')->pipe(RemoveRule::class);
    }
}
