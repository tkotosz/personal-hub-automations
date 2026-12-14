<?php

declare(strict_types=1);

namespace App\Application\RunRule;

use App\Application\RunRule\Component\StartByHand;
use App\Application\RunRule\Data\HandRun;
use App\Domain\InvalidRule;
use App\Domain\RuleNotFound;
use App\Domain\RuleNotStarted;
use App\Domain\Run;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** The use case: a rule run now by the owner, with inputs (on or off, whatever its trigger). */
final readonly class RunRule
{
    /** @return Pipeline<HandRun, Run, RuleNotFound|InvalidRule|RuleNotStarted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(HandRun::class, 'Run rule')->pipe(StartByHand::class);
    }
}
