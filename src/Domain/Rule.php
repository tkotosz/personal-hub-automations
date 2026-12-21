<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * A rule of the owner's: "when this happens, do that". Its name, its document (trigger and
 * steps), whether it is on, why it paused itself (it started too often: the owner turns it on
 * again), and whether a run that fails for good notifies the owner.
 */
final class Rule
{
    /** @param non-empty-string $id */
    public function __construct(
        public readonly string $id,
        public private(set) string $name,
        public private(set) Document $document,
        public private(set) bool $enabled,
        public private(set) ?string $pausedReason,
        public private(set) bool $notifyOnFailure,
        public readonly DateTimeImmutable $createdAt,
        public private(set) DateTimeImmutable $updatedAt,
        public int $revision = 1,
        public ?string $nextStart = null,
        public ?string $scheduleWarning = null,
    ) {
    }

    public function change(string $name, Document $document, bool $notifyOnFailure, DateTimeImmutable $at): void
    {
        $this->name = $name;
        $this->document = $document;
        $this->notifyOnFailure = $notifyOnFailure;
        ++$this->revision;
        $this->updatedAt = $at;
    }

    /** On or off; turning it on clears a pause. */
    public function switch(bool $on, DateTimeImmutable $at): void
    {
        $this->enabled = $on;
        $this->pausedReason = null;
        ++$this->revision;
        $this->updatedAt = $at;
    }

    /** Off, by itself, with the reason (shown to the owner). */
    public function pause(string $reason, DateTimeImmutable $at): void
    {
        $this->enabled = false;
        $this->pausedReason = $reason;
        ++$this->revision;
        $this->updatedAt = $at;
    }
}
