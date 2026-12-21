<?php

declare(strict_types=1);

namespace App\Application\Preview;

use App\Application\Preview\Component\Simulate;
use App\Application\Preview\Data\Forecast;
use App\Application\Preview\Data\Sample;
use App\Domain\InvalidRule;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

final readonly class Preview
{
    /** @return Pipeline<Sample,Forecast,InvalidRule|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Sample::class, 'Preview')->pipe(Simulate::class);
    }
}
