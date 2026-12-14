<?php

declare(strict_types=1);

namespace App\Tests\Unit\Presentation\Cli\Worker;

use App\Presentation\Cli\Worker\FailedRounds;
use PHPUnit\Framework\TestCase;

/** When the worker gives up so Docker starts it again with new connections. */
final class FailedRoundsTest extends TestCase
{
    public function testTheWorkerEndsAfterTheLimitOfFailedRoundsInARow(): void
    {
        $failed = new FailedRounds();

        for ($round = 1; $round < FailedRounds::LIMIT; ++$round) {
            self::assertFalse($failed->oneMore(), "round $round");
        }

        self::assertTrue($failed->oneMore());
        self::assertSame(FailedRounds::LIMIT, $failed->inARow());
    }

    public function testARoundThatWorksStartsTheCountAgain(): void
    {
        $failed = new FailedRounds();
        for ($round = 1; $round < FailedRounds::LIMIT; ++$round) {
            $failed->oneMore();
        }

        $failed->none();

        self::assertSame(0, $failed->inARow());
        self::assertFalse($failed->oneMore());
    }
}
