<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Condition;
use App\Domain\Operator;
use App\Domain\Schedule;
use App\Domain\Values;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;

/** The edges of references, conditions and schedules (the rules themselves are the features'). */
final class ValuesTest extends TestCase
{
    public function testAReferenceAloneKeepsItsTypeAndInsideATextIsWrittenIn(): void
    {
        $values = new Values(['steps' => ['a' => ['n' => 5, 'list' => ['x', 'y'], 'yes' => true, 'none' => null]]]);

        self::assertSame(5, $values->resolve('{{ steps.a.n }}'));
        self::assertSame(['x', 'y'], $values->resolve('{{steps.a.list}}'));
        self::assertSame('y', $values->resolve('{{ steps.a.list.1 }}'));
        self::assertSame(
            '5 of ["x","y"], true, , ',
            $values->resolve(
                '{{ steps.a.n }} of {{ steps.a.list }}, {{ steps.a.yes }}, {{ steps.a.none }}, {{ steps.nowhere }}',
            ),
        );
        self::assertSame(
            ['id' => 5, 'keep' => 'as is'],
            $values->resolve(['id' => '{{ steps.a.n }}', 'keep' => 'as is']),
        );
        self::assertNull($values->resolve('{{ steps.a.n.deeper }}'));
        self::assertSame(['steps.a', 'trigger.x'], Values::references(['k' => '{{ steps.a }} and {{trigger.x}}']));
    }

    /** @return iterable<string, array{Operator, mixed, mixed, bool}> */
    public static function conditions(): iterable
    {
        yield 'equal numbers as text' => [Operator::Equals, '5', 5, true];
        yield 'equal texts differ in case' => [Operator::Equals, 'Ride', 'ride', false];
        yield 'not in' => [Operator::NotIn, 'cycling', ['running'], true];
        yield 'exists: empty text is none' => [Operator::Exists, '', true, false];
        yield 'exists false: null' => [Operator::Exists, null, false, true];
        yield 'dots and case' => [Operator::Matches, 'Éj.Fény.1080p', 'éj*fény*', true];
        yield 'punctuation is literal' => [Operator::Matches, 'aXb', 'a.b', false];
        yield 'no overlap' => [Operator::Matches, 'abba', 'abb*ba', false];
        yield 'ends anchored' => [Operator::Matches, 'ababa', 'a*b', false];
        yield 'star may be empty' => [Operator::Matches, 'film', 'Fi**lm', true];
        yield 'no value' => [Operator::Matches, null, '*', false];
        yield 'contains text' => [Operator::Contains, 'Morning ride', 'ride', true];
        yield 'contains in list' => [Operator::Contains, ['a', 'b'], 'b', true];
        yield 'greater number' => [Operator::GreaterThan, 10, '9.5', true];
        yield 'greater time' => [Operator::GreaterThan, '2026-12-15T09:00:00Z', '2026-12-15T08:00:00Z', true];
        yield 'greater nothing' => [Operator::GreaterThan, 'a', 'b', false];
        yield 'within: an hour ago' => [Operator::Within, '2026-12-15T07:00:00Z', '2h', true];
        yield 'within: a day ago' => [Operator::Within, '2026-12-14T08:00:00Z', '2h', false];
        yield 'older than' => [Operator::OlderThan, '2026-12-14T08:00:00Z', '2h', true];
        yield 'within: no time' => [Operator::Within, 'yesterday', '2h', false];
        yield 'older than: no time' => [Operator::OlderThan, null, '2h', false];
    }

    #[DataProvider('conditions')]
    public function testConditions(Operator $operator, mixed $value, mixed $operand, bool $holds): void
    {
        $now = new DateTimeImmutable('2026-12-15T08:00:00Z');

        self::assertSame($holds, new Values([])->hold([new Condition($value, $operator, $operand)], $now));
    }

    public function testASchedulesSlotIsItsMinuteInTheOwnersTime(): void
    {
        $daily = Schedule::from('day', '06:30');
        $hourly = Schedule::from('hour', ':05');

        self::assertNotNull($daily);
        self::assertNotNull($hourly);
        self::assertSame('2026-12-15T06:30', $daily->slot(new DateTimeImmutable('2026-12-15T06:30:59')));
        self::assertNull($daily->slot(new DateTimeImmutable('2026-12-15T07:30:00')));
        self::assertSame('2026-12-15T23:05', $hourly->slot(new DateTimeImmutable('2026-12-15T23:05:00')));
        self::assertNull(Schedule::from('week', '06:30'));
        self::assertNull(Schedule::from('day', '6:30'));
    }
}
