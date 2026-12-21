<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\InvalidRule;
use App\Domain\Notification;
use App\Domain\ReminderSpec;
use App\Domain\Urgency;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/** The edges of what a notification says to the notifier (the reminders' rules are the features'). */
final class NotificationTest extends TestCase
{
    public function testANotificationWithoutTheStickyFieldsLeavesThemOut(): void
    {
        $data = new Notification('r1', 'run:r1', 'Ready', null, null, Urgency::Normal)->data();

        self::assertSame(['dedupeKey', 'title', 'urgency'], array_keys($data));
    }

    public function testFalseFlagsAndNoActionsAreLeftOut(): void
    {
        $data = new Notification('r1', 'k', 'Ready', null, null, Urgency::Normal, null, null, 'g', false, false, [])
            ->data();

        self::assertSame('g', $data['group']);
        self::assertArrayNotHasKey('sticky', $data);
        self::assertArrayNotHasKey('silent', $data);
        self::assertArrayNotHasKey('actions', $data);
    }

    public function testTheFieldsAskedForAreEmitted(): void
    {
        $actions = [['title' => 'Done', 'link' => '/a/done'], ['title' => 'Later', 'link' => '/a/later']];
        $data = new Notification('r1', 'k', 'Ready', null, null, Urgency::Normal, null, null, 'g', true, true, $actions)
            ->data();

        self::assertTrue($data['sticky']);
        self::assertTrue($data['silent']);
        self::assertSame($actions, $data['actions']);
    }

    public function testASnoozeIsADurationAndNothingElse(): void
    {
        $zone = new DateTimeZone('UTC');
        $base = ['title' => 'Lunch', 'date' => '2027-03-15'];

        self::assertNotInstanceOf(InvalidRule::class, ReminderSpec::from($base + ['snooze' => '15m'], $zone));
        foreach (['soon', 60, '0m', '1w', ''] as $bad) {
            self::assertInstanceOf(InvalidRule::class, ReminderSpec::from($base + ['snooze' => $bad], $zone));
        }
    }
}
