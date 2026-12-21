<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * `notify`: a notification on the owner's phone, through the platform's notifier: a title, a line
 * of text, a link into the admin app (a path, `/videos?video=…`), how urgent. Each may hold
 * references. With once set, the first automatic notification turns the rule off.
 */
final readonly class NotifyStep implements Step
{
    /** @param list<Condition> $if */
    public function __construct(
        public string $id,
        public array $if,
        public string $title,
        public ?string $text,
        public ?string $link,
        public Urgency $urgency,
        public bool $once,
        public ?string $oncePer,
        public ?string $channels = null,
        public ?Duration $expiresIn = null,
    ) {
    }
}
