<?php

declare(strict_types=1);

namespace App\Infrastructure\Events;

use App\Domain\Announcements;
use App\Domain\Notification;
use App\Domain\Run;
use PDO;
use RuntimeException;
use Throwable;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * The announcements recorded in the outbox (on the service's database connection: in the
 * transaction open there, or in one of their own), for the worker to send: `automations.notification.requested`
 * (personal-hub contract/notifications.md) and `automations.run.finished` (`{ id, ruleId, status }`).
 */
final readonly class OutboxAnnouncements implements Announcements
{
    public function __construct(private EventRecorder $events, private PDO $pdo)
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
        // the outbox records only inside a transaction: the one open (an event handler's), or its own
        $own = !$this->pdo->inTransaction();
        try {
            if ($own) {
                $this->pdo->beginTransaction();
            }
            $this->events->record($type, $subject, $data);
            if ($own) {
                $this->pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($own) {
                $this->rollBackOwn();
            }
            throw new RuntimeException("$type could not be recorded: " . $exception->getMessage(), 0, $exception);
        }
    }

    /** The transaction it opened, rolled back (beginTransaction may have failed: then none is open). */
    private function rollBackOwn(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
