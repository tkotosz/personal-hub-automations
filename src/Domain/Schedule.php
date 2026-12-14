<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

use function Safe\preg_match;

/**
 * When a scheduled rule starts, in the owner's time zone: every day at a time
 * (`{ every: day, at: "06:30" }`) or every hour at a minute (`{ every: hour, at: ":15" }`).
 */
final readonly class Schedule
{
    private function __construct(public bool $daily, public int $hour, public int $minute)
    {
    }

    /** The schedule, or null when the text is none. */
    public static function from(mixed $every, mixed $at): ?self
    {
        if ($every === 'day' && is_string($at) && preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $at, $time) === 1) {
            return new self(true, (int) ($time[1] ?? 0), (int) ($time[2] ?? 0));
        }
        if ($every === 'hour' && is_string($at) && preg_match('/^:([0-5][0-9])$/', $at, $time) === 1) {
            return new self(false, 0, (int) ($time[1] ?? 0));
        }

        return null;
    }

    /**
     * The start this minute stands for (`2026-12-15T06:30`, the key that starts a rule once per
     * slot), or null when the minute is none of the schedule's.
     *
     * @param DateTimeImmutable $local the minute, in the owner's time zone
     */
    public function slot(DateTimeImmutable $local): ?string
    {
        $minute = (int) $local->format('i');
        $due = $this->daily
            ? (int) $local->format('G') === $this->hour && $minute === $this->minute
            : $minute === $this->minute;

        return $due ? $local->format('Y-m-d\TH:i') : null;
    }
}
