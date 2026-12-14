<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * A notification for the owner, as personal-hub's notifier takes it
 * (`automations.notification.requested`, contract/notifications.md): delivered once per
 * `dedupeKey`, so a step tried again never notifies twice.
 */
final readonly class Notification
{
    public function __construct(
        public string $subject,
        public string $dedupeKey,
        public string $title,
        public ?string $text,
        public ?string $link,
        public Urgency $urgency,
    ) {
    }

    /** @return array<string, string> the event's `data` */
    public function data(): array
    {
        return array_filter([
            'dedupeKey' => mb_substr($this->dedupeKey, 0, 200),
            'title' => mb_substr(trim($this->title) === '' ? 'Automation' : $this->title, 0, 100),
            'text' => $this->text === null || $this->text === '' ? null : mb_substr($this->text, 0, 300),
            'link' => $this->link !== null && str_starts_with($this->link, '/') ? mb_substr($this->link, 0, 500) : null,
            'urgency' => $this->urgency->value,
        ], static fn (?string $value): bool => $value !== null);
    }
}
