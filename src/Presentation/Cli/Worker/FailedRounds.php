<?php

declare(strict_types=1);

namespace App\Presentation\Cli\Worker;

/**
 * The worker's rounds that failed in a row. A connection to the database or the broker breaks
 * when the other side restarts (a platform deploy can recreate the database) and stays broken in
 * this process, so every round after it fails too. After LIMIT failed rounds in a row the worker
 * ends with a failure, and Docker (`restart: unless-stopped`) starts it again with new
 * connections. A round that works starts the count again.
 */
final class FailedRounds
{
    public const int LIMIT = 5;

    private int $inARow = 0;

    /** One more round failed: whether that makes LIMIT in a row. */
    public function oneMore(): bool
    {
        ++$this->inARow;

        return $this->inARow >= self::LIMIT;
    }

    /** A round worked. */
    public function none(): void
    {
        $this->inARow = 0;
    }

    public function inARow(): int
    {
        return $this->inARow;
    }
}
