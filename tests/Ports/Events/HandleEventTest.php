<?php

declare(strict_types=1);

namespace App\Tests\Ports\Events;

use App\Application\TakeEvent\Data\EventArrived;
use App\Application\TakeEvent\Data\Taken;
use App\Application\TakeEvent\TakeEvent;
use App\Presentation\Events\HandleEvent;
use App\Tests\TestContainer;
use CloudEvents\V1\CloudEvent;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Safe\DateTimeImmutable;
use Tkotosz\CloudEventsOutbox\Pdo\Deduplication;
use Tkotosz\Container\Container;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipelines;
use Turnout\Testing\StandIn;

/**
 * A port test of the way in for events: any event made into TakeEvent's command (its id, type,
 * source, subject, time and data), handled once (a repeat skipped), and a use case that broke
 * thrown, so the message stays on the queue.
 */
final class HandleEventTest extends TestCase
{
    public function testTheEventIsTheCommandAndARepeatIsSkipped(): void
    {
        $received = [];
        $take = Pipeline::for(EventArrived::class)->pipe(
            static function (EventArrived $event) use (&$received): Taken {
                $received[] = $event;

                return new Taken(1, 0);
            },
        );
        $handle = self::handler($take);
        $event = new CloudEvent(
            'e1',
            'activities',
            'activities.activity.imported',
            ['id' => 'a1'],
            subject: 'a1',
            time: new DateTimeImmutable('2026-12-15T08:00:00.123Z'),
        );

        $handle($event);
        $handle($event);

        self::assertEquals([new EventArrived(
            'e1',
            'activities.activity.imported',
            'activities',
            'a1',
            '2026-12-15T08:00:00.123Z',
            ['id' => 'a1'],
        )], $received);
    }

    public function testAUseCaseThatBrokeThrows(): void
    {
        $handle = self::handler(StandIn::giving(
            new BrokenPipe(new RuntimeException('database down'), 'StartAndResume'),
        ));

        try {
            $handle(new CloudEvent('e1', 'activities', 'activities.activity.imported', subject: 'a1'));
            self::fail('The failure was swallowed');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('database down', $e->getMessage());
        }
    }

    /** @param StandIn|Pipeline<EventArrived, Taken, BrokenPipe> $take */
    private static function handler(StandIn|Pipeline $take): HandleEvent
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec(
            'CREATE TABLE processed_events (consumer TEXT, event_id TEXT, processed_at TEXT, '
            . 'PRIMARY KEY (consumer, event_id))',
        );

        return TestContainer::create([
            Pipelines::class => static fn (Container $c): Pipelines => new Pipelines($c)->with([
                TakeEvent::class => $take,
            ]),
            Deduplication::class => new Deduplication($pdo),
        ])->get(HandleEvent::class);
    }
}
