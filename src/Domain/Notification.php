<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeZone;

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
        public ?string $channels = null,
        public ?string $expiresAt = null,
        public ?string $group = null,
        public bool $sticky = false,
        public bool $silent = false,
        /** @var list<array{title:string,link:string}> at most two buttons */
        public array $actions = [],
    ) {
    }

    /** @return array<string, mixed> the event's `data` */
    public function data(): array
    {
        return array_filter([
            'dedupeKey' => mb_substr($this->dedupeKey, 0, 200),
            'title' => mb_substr(trim($this->title) === '' ? 'Automation' : $this->title, 0, 100),
            'text' => $this->text === null || $this->text === '' ? null : mb_substr($this->text, 0, 300),
            'link' => $this->link !== null && self::link($this->link) ? mb_substr($this->link, 0, 500) : null,
            'channels' => $this->channels,
            'expiresAt' => Calendar::instant($this->expiresAt)?->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.v\Z'),
            'urgency' => $this->urgency->value,
            'group' => $this->group === null ? null : mb_substr($this->group, 0, 200),
            'sticky' => $this->sticky ? true : null,
            'silent' => $this->silent ? true : null,
            'actions' => $this->actions === [] ? null : array_slice($this->actions, 0, 2),
        ], static fn (mixed $value): bool => $value !== null);
    }

    public static function link(mixed $link): bool
    {
        return is_string($link) && str_starts_with($link, '/') && !str_starts_with($link, '//')
            && !str_contains($link, '\\') && strpbrk($link, "\r\n\t") === false && mb_strlen($link) <= 500;
    }

    public static function channel(mixed $value): bool
    {
        return in_array($value, ['push', 'email', 'both', 'push-then-email'], true);
    }
}
