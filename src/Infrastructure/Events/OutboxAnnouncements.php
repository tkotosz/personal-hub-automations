<?php

declare(strict_types=1);

namespace App\Infrastructure\Events;

use App\Domain\Announcements;
use App\Domain\Decision;
use App\Domain\Notification;
use App\Domain\Run;
use App\Domain\Withdrawal;
use App\Infrastructure\RunRecords;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * The announcements recorded in the outbox (on the service's database connection: in the
 * transaction open there, or in one of their own), for the worker to send: `automations.notification.requested`
 * and `.withdrawn` (personal-hub contract/notifications.md) and `automations.run.finished` (`{ id, ruleId, status }`).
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

    public function withdraw(Withdrawal $withdrawal): void
    {
        $this->record('automations.notification.withdrawn', $withdrawal->subject, $withdrawal->data());
    }

    public function notifyPer(string $ruleId, string $key, Notification $notification): bool
    {
        return $this->record(
            'automations.notification.requested',
            $notification->subject,
            $notification->data(),
            $ruleId,
            key: $key,
        );
    }

    public function notifyOnce(string $ruleId, Notification $notification, DateTimeImmutable $at): bool
    {
        return $this->record(
            'automations.notification.requested',
            $notification->subject,
            $notification->data(),
            $ruleId,
            $at,
        );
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
    private function record(
        string $type,
        string $subject,
        array $data,
        ?string $ruleId = null,
        ?DateTimeImmutable $at = null,
        ?string $key = null,
    ): bool {
        // the outbox records only inside a transaction: the one open (an event handler's), or its own
        $own = !$this->pdo->inTransaction();
        try {
            if ($own) {
                $this->pdo->beginTransaction();
            }
            $send = true;
            if ($ruleId !== null && $key !== null) {
                $claim = $this->pdo->prepare(
                    'INSERT INTO notification_claims (rule_id, claim_key)'
                    . ' SELECT id, ? FROM rules WHERE id = ? AND enabled ON CONFLICT DO NOTHING',
                );
                $claim->execute([$key, $ruleId]);
                $send = $claim->rowCount() === 1;
            } elseif ($ruleId !== null && $at !== null) {
                // Concurrent matches compete for the same row. Only the winner writes to the outbox.
                $claim = $this->pdo->prepare(
                    'UPDATE rules SET revision=revision+1, enabled = false, updated_at = ? WHERE id = ? AND enabled',
                );
                $claim->execute([RunRecords::time($at), $ruleId]);
                $send = $claim->rowCount() === 1;
            }
            if ($send) {
                $this->events->record($type, $subject, $data);
            }
            if ($own) {
                $this->pdo->commit();
            }

            return $send;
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
    public function decision(Decision $decision): void
    {
        $this->record('automations.decision.changed', $decision->id, [
            'id' => $decision->id,
            'status' => $decision->status->value,
            'choice' => $decision->choice === null ? null : $decision->choices[$decision->choice]->label ?? null,
            'ruleId' => $decision->ruleId(),
        ]);
    }

    public function changed(string $id, int $revision, ?string $ruleId): void
    {
        $this->record('automations.reminder.changed', $id, ['id' => $id, 'revision' => $revision, 'ruleId' => $ruleId]);
    }
}
