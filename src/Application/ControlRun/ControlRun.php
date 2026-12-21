<?php

declare(strict_types=1);

namespace App\Application\ControlRun;

use App\Application\ControlRun\Component\Resolve;
use App\Application\ControlRun\Data\Decision;
use App\Domain\InvalidRule;
use App\Domain\Run;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

final readonly class ControlRun
{
    /** @return Pipeline<Decision,Run,InvalidRule|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Decision::class, 'ControlRun')->pipe(Resolve::class);
    }
}
