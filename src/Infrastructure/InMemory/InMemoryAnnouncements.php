<?php

declare(strict_types=1);

namespace App\Infrastructure\InMemory;

use App\Domain\Announcements;
use App\Domain\Notification;
use App\Domain\Run;

/** What the app would announce, only listed: for the application tests. */
final class InMemoryAnnouncements implements Announcements
{
    /** @var list<Notification> */
    public array $notifications = [];

    /** @var list<string> each run finished, `<run id> <status>` */
    public array $finished = [];

    public function notify(Notification $notification): void
    {
        foreach ($this->notifications as $sent) {
            if ($sent->dedupeKey === $notification->dedupeKey) {
                return;
            }
        }
        $this->notifications[] = $notification;
    }

    public function finished(Run $run): void
    {
        $this->finished[] = "$run->id {$run->status->value}";
    }
}
