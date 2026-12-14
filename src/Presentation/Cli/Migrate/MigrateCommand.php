<?php

declare(strict_types=1);

namespace App\Presentation\Cli\Migrate;

use Turnout\Console\Command;
use Turnout\Console\NoInput;
use Turnout\Console\Outcome;
use Turnout\Console\SomethingBroke;
use Turnout\Pipeline\Pipeline;

/**
 * `db:migrate`: what the `-migrate` container runs before the service starts: the database's
 * migrations (`migrations/*.sql`, each once), then the broker's exchange and the service's queue
 * with its bindings.
 */
#[Command('db:migrate', 'Runs the database migrations and declares the broker exchange and queue')]
final readonly class MigrateCommand
{
    /** @return Pipeline<NoInput, Outcome, never> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(NoInput::class, 'Migrate command')
            ->pipe(RunMigrations::class)
            ->pipeError(SomethingBroke::class);
    }
}
