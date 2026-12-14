<?php

declare(strict_types=1);

namespace App\Infrastructure\Events;

use App\Domain\Announcements;
use App\Domain\Notification;
use App\Domain\Run;
use RuntimeException;
use Throwable;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * The announcements recorded in the outbox (on the service's database connection, in the
 * transaction open there, if any), for the worker to send: `automations.notification.requested`
 * (personal-hub contract/notifications.md) and `automations.run.finished` (`{ id, ruleId, status }`).
 */
final readonly class OutboxAnnouncements implements Announcements
{
    public function __construct(private EventRecorder $events)
    {
    }

    public function notify(Notification $notification): void
    {
        $this->record('automations.notification.requested', $notification->subject, $notification->data());
    }

    public function finished(Run $run): void
    {
        $this->record('automations.run.finished', $run->id, [
            'id' => $run->id,
            'ruleId' => $run->ruleId,
            'status' => $run->status->value,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function record(string $type, string $subject, array $data): void
    {
        try {
            $this->events->record($type, $subject, $data);
        } catch (Throwable $exception) {
            throw new RuntimeException("$type could not be recorded: " . $exception->getMessage(), 0, $exception);
        }
    }
}
