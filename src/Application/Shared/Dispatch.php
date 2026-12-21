<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\CallStep;
use App\Domain\Run;
use App\Domain\Tool;

final readonly class Dispatch
{
    /** @param array<string,mixed> $inputs */
    public function __construct(public Run $run, public CallStep $step, public Tool $tool, public array $inputs)
    {
    }
}
