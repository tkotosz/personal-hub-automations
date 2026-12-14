<?php

declare(strict_types=1);

namespace App\Presentation\Cli\Worker;

use Turnout\Pipeline\Report;

/** A round of the worker done: answered Stop when the worker is asked to stop (Ctrl+C, SIGTERM). */
final readonly class Round implements Report
{
    public function __construct(public int $number, public int $sent, public int $handled)
    {
    }
}
