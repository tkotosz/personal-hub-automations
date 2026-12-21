<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Withdrawal;
use PHPUnit\Framework\TestCase;

final class WithdrawalTest extends TestCase
{
    public function testTheDataIsWhatTheNotifierTakes(): void
    {
        $withdrawal = new Withdrawal(
            'r1',
            'withdraw:reminder:r1:3',
            'reminder:r1',
            'Snoozed: Lunch',
            'Snoozed until 13:00',
        );

        self::assertSame([
            'dedupeKey' => 'withdraw:reminder:r1:3',
            'group' => 'reminder:r1',
            'title' => 'Snoozed: Lunch',
            'text' => 'Snoozed until 13:00',
        ], $withdrawal->data());
    }

    public function testNoTextIsLeftOutAndALongTitleIsCutTo100Characters(): void
    {
        $data = new Withdrawal('r1', 'k', 'reminder:r1', 'Cancelled: ' . str_repeat('é', 120))->data();

        self::assertArrayNotHasKey('text', $data);
        self::assertSame(100, mb_strlen($data['title']));
    }
}
