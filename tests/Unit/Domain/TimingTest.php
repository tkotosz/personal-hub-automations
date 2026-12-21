<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Calendar;
use App\Domain\ReminderSpec;
use App\Domain\Timing;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;

final class TimingTest extends TestCase
{
    public function testClockChangesAndImpossibleCalendar(): void
    {
        $zone = new DateTimeZone('Europe/Budapest');
        $calendar = Calendar::from('30 2 * * *');
        self::assertNotNull($calendar);
        $spring = $calendar->seek(new DateTimeImmutable('2027-03-28T00:00Z'), $zone);
        self::assertSame('2027-03-28 01:00', $spring?->format('Y-m-d H:i'));
        $fall = $calendar->seek(new DateTimeImmutable('2027-10-31T00:00Z'), $zone);
        self::assertNotNull($fall);
        self::assertSame('2027-10-31 00:30', $fall->format('Y-m-d H:i'));
        self::assertSame('2027-11-01 01:30', $calendar->seek($fall, $zone)?->format('Y-m-d H:i'));
        self::assertNull(Calendar::from('0 8 31 2 *'));
        self::assertNull(Timing::from(['every' => '1s']));
        self::assertNull(Timing::from(['at' => '2027-02-29T05:30:00Z']));
    }

    public function testAnchorBoundedReplayAndExpiry(): void
    {
        $zone = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('2027-01-03T08:13:00Z');
        $first = new DateTimeImmutable('2027-01-01T08:00:00Z');
        foreach (['latest' => 1, 'replay' => 10, 'skip' => 0] as $policy => $count) {
            $timing = Timing::from(['every' => '1h', 'anchor' => $first->format(DATE_ATOM), 'missed' => $policy]);
            self::assertNotNull($timing);
            [$slots, $next, $warning] = $timing->due($first, $now, $zone);
            self::assertCount($count, $slots);
            self::assertSame('09:00', $next?->format('H:i'));
            self::assertEquals($next, $timing->first($now, $zone));
            self::assertSame($policy === 'latest', $warning === null);
            if ($policy === 'replay') {
                self::assertEquals($first, $slots[0]);
                self::assertEquals($first->modify('+9 hours'), $slots[9]);
            }
        }
        $expired = Timing::from(['at' => $first->format(DATE_ATOM), 'expiry' => '1d']);
        self::assertNotNull($expired);
        self::assertSame([], $expired->due($first, $now, $zone)[0]);
    }

    public function testLeapDayMonthEndAndTimedEvent(): void
    {
        foreach (['29 2 *' => '2028-02-29', 'L * *' => '2025-02-28', '31 * *' => '2025-03-31'] as $cron => $next) {
            $spec = ReminderSpec::from(['date' => '2025-01-31', 'title' => 'Appointment', 'type' => 'event',
                'time' => '10:30', 'repeat' => $cron], new DateTimeZone('UTC'));
            self::assertInstanceOf(ReminderSpec::class, $spec);
            self::assertSame($next, $spec->following('2025-01-31'));
            $warnings = $spec->warnings('2025-01-31');
            self::assertSame('30 18:00', $warnings[0]->format('d H:i'));
            self::assertSame('31 09:30', $warnings[1]->format('d H:i'));
        }
    }
}
