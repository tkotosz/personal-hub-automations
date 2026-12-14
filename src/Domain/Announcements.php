<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

/**
 * What the app tells the rest of the hub, as events: notifications for the owner, and a run
 * finished (`automations.run.finished`, so a rule can react to another's end).
 */
interface Announcements
{
    /** @throws RuntimeException it could not be recorded */
    public function notify(Notification $notification): void;

    /** @throws RuntimeException it could not be recorded */
    public function finished(Run $run): void;
}
