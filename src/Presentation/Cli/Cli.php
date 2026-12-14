<?php

declare(strict_types=1);

namespace App\Presentation\Cli;

use App\Presentation\Cli\Migrate\MigrateCommand;
use App\Presentation\Cli\Worker\WorkerCommand;
use Turnout\Console\Commands;

/** The console commands `vendor/bin/turnout` lists beside its own: the `-migrate` and `-worker` containers run them. */
final readonly class Cli implements Commands
{
    public function commands(): array
    {
        return [
            MigrateCommand::class,
            WorkerCommand::class,
        ];
    }
}
