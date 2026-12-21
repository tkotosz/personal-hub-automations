<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * The withdrawal of a notification group, as personal-hub's notifier takes it
 * (`automations.notification.withdrawn`, contract/notifications.md, "Withdrawing"): handled once per
 * `dedupeKey`.
 */
final readonly class Withdrawal
{
    public function __construct(
        public string $subject,
        public string $dedupeKey,
        public string $group,
        public string $title,
        public ?string $text = null,
    ) {
    }

    /** @return array<string, string> the event's `data` */
    public function data(): array
    {
        return array_filter([
            'dedupeKey' => mb_substr($this->dedupeKey, 0, 200),
            'group' => mb_substr($this->group, 0, 200),
            'title' => mb_substr($this->title, 0, 100),
            'text' => $this->text === null || $this->text === '' ? null : mb_substr($this->text, 0, 300),
        ], static fn (?string $value): bool => $value !== null);
    }
}
