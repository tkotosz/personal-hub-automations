<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use RuntimeException;

/**
 * What the app tells the rest of the hub, as events: notifications for the owner and their withdrawal, and a run
 * finished (`automations.run.finished`, so a rule can react to another's end).
 */
interface Announcements
{
    /** @throws RuntimeException it could not be recorded */
    public function notify(Notification $notification): void;

    /**
     * Turn off an enabled rule and record the notification together. False if another run got there first.
     *
     * @throws RuntimeException it could not be recorded
     */
    public function notifyOnce(string $ruleId, Notification $notification, DateTimeImmutable $at): bool;

    /** @throws RuntimeException it could not be recorded */
    public function notifyPer(string $ruleId, string $key, Notification $notification): bool;

    /** @throws RuntimeException it could not be recorded */
    public function withdraw(Withdrawal $withdrawal): void;

    /**
     * A run ended; not told of one that stopped with nothing done (Run::didNothing()).
     *
     * @throws RuntimeException it could not be recorded
     */
    public function finished(Run $run): void;
    public function changed(string $id, int $revision, ?string $ruleId): void;

    /**
     * A decision was asked, answered, opened again, expired or withdrawn.
     *
     * @throws RuntimeException it could not be recorded
     */
    public function decision(Decision $decision): void;
}
