<?php

declare(strict_types=1);

namespace App\Presentation\Cli\Worker;

use Symfony\Component\Console\Attribute\Option;

/** `worker:run [--once] [--pause=2]`. */
final readonly class WorkerInput
{
    /** @param int<0, 3600> $pause */
    public function __construct(
        #[Option('One round, then stop (for tests and by hand)')]
        public bool $once = false,
        #[Option('Seconds between rounds when nothing was waiting')]
        public int $pause = 2,
    ) {
    }
}
