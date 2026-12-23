<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Choice;
use App\Domain\Decision;
use App\Domain\Urgency;
use App\Domain\Values;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;

final class DecisionTest extends TestCase
{
    /** @param non-empty-list<Choice> $choices */
    #[DataProvider('choices')]
    public function testOnlyAFewHarmlessChoicesWithShortLabelsAreButtons(array $choices, int $buttons): void
    {
        self::assertCount($buttons, self::decision($choices)->notification()->actions);
    }

    /** @return iterable<string, array{non-empty-list<Choice>, int}> */
    public static function choices(): iterable
    {
        $one = new Choice(str_repeat('a', 30), []);
        yield 'one' => [[$one], 1];
        yield 'two' => [[$one, new Choice('No', [])], 2];
        yield 'three' => [[$one, new Choice('No', []), new Choice('Later', [])], 0];
        yield 'a long label' => [[new Choice(str_repeat('a', 31), [])], 0];
        yield 'one that deletes' => [[$one, new Choice('No', [['call' => 'x', 'allowDestructive' => true]])], 0];
    }

    public function testAButtonLeadsToItsChoiceWithTheKeyOnlyItHas(): void
    {
        $notification = self::decision([new Choice('Yes', []), new Choice('No', [])])->notification();

        self::assertSame('/decisions/d1', $notification->link);
        self::assertSame('/decisions/d1/answer?choice=1&key=secret', $notification->actions[1]['link']);
    }

    public function testWhatIsShownKeepsReferencesThatLeadNowhereYet(): void
    {
        $values = new Values(['steps' => ['a' => ['id' => 5, 'text' => '{{ steps.b.id }}']]]);

        self::assertSame(
            [5, 'No. 5 of {{ steps.b.id }}', '{{ steps.b.id }}', true],
            $values->shown(['{{ steps.a.id }}', 'No. {{ steps.a.id }} of {{ steps.b.id }}', '{{ steps.b.id }}', true]),
        );
        self::assertSame('{{ steps.b.id }}', $values->shown('{{ steps.a.text }}'));
    }

    /** @param non-empty-list<Choice> $choices */
    private static function decision(array $choices): Decision
    {
        return new Decision(
            'd1',
            'agent:claude',
            'k',
            'claude',
            'Do it?',
            null,
            null,
            Urgency::Normal,
            $choices,
            ['manual' => []],
            [],
            [],
            'secret',
            null,
            new DateTimeImmutable('2026-12-20T10:00:00Z'),
            null,
        );
    }
}
