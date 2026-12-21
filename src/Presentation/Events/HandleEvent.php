<?php

declare(strict_types=1);

namespace App\Presentation\Events;

use App\Application\TakeEvent\Data\EventArrived;
use App\Application\TakeEvent\TakeEvent;
use CloudEvents\V1\CloudEventInterface;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use Tkotosz\CloudEventsOutbox\Pdo\Deduplication;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipelines;

/**
 * The way in for events: each event the worker takes from the queue, handled once (deduplicated by
 * its id, in the work's transaction) by TakeEvent (any type: rules start on it, waits end on it),
 * inside a consumer span that continues the trace of the change that recorded it. A use case's
 * `BrokenPipe` throws, so the message goes back on the queue and is tried again in a later round.
 */
final readonly class HandleEvent
{
    public function __construct(
        private Pipelines $pipelines,
        private Deduplication $once,
        private LoggerInterface $logger,
    ) {
    }

    /** @throws Throwable what the work throws: the event stays on the queue */
    public function __invoke(CloudEventInterface $event): void
    {
        $parent = TraceContextPropagator::getInstance()->extract(array_filter([
            'traceparent' => $event->getExtension('traceparent'),
            'tracestate' => $event->getExtension('tracestate'),
        ], is_string(...)));
        $span = Globals::tracerProvider()->getTracer('automations')
            ->spanBuilder('consume ' . $event->getType())
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setParent($parent)
            ->startSpan();
        $scope = $span->activate();
        try {
            $ran = $this->once->once(
                Subscriptions::QUEUE . ':' . hash('sha256', $event->getSource()),
                $event,
                $this->work(...)
            );
            $this->logger->info($ran ? 'Event handled' : 'Event seen before: skipped', [
                'eventType' => $event->getType(),
                'eventId' => $event->getId(),
            ]);
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /** @throws RuntimeException when the use case's store is down */
    private function work(CloudEventInterface $event): void
    {
        $time = $event->getTime();
        $result = $this->pipelines->run(TakeEvent::class, new EventArrived(
            $event->getId(),
            $event->getType(),
            $event->getSource(),
            $event->getSubject(),
            $time === null ? '' : $time->format('Y-m-d\\TH:i:s.v\\Z'),
            $event->getData(),
        ));
        if ($result instanceof BrokenPipe) {
            throw new RuntimeException(
                "Handling {$event->getType()} broke: {$result->exception->getMessage()}",
                0,
                $result->exception,
            );
        }
    }
}
