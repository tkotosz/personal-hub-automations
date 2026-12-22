<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Safe\DateTimeImmutable as SafeDate;

final class Reminder
{
    /** @param list<string> $completed */
    public function __construct(
        public string $id,
        public string $source,
        public string $key,
        public ReminderSpec $spec,
        public string $day,
        public int $revision = 1,
        public int $sourceRevision = 0,
        public string $status = 'OPEN',
        public ?int $next = null,
        public ?int $snooze = null,
        public bool $repeat = false,
        public array $completed = [],
        public bool $alerted = false,
        public bool $closing = false,
    ) {
    }

    /** @return array<array-key,mixed> */
    public function state(): array
    {
        return ['spec' => $this->spec->raw + ['zone' => $this->spec->zone->getName()]] + get_object_vars($this);
    }

    public static function restore(mixed $row): self
    {
        if (!is_array($row) || !is_array($row['spec'] ?? null)) {
            throw new RuntimeException('Invalid reminder.');
        }
        /** @var array<string,mixed> $fields */
        $fields = $row['spec'];
        $spec = ReminderSpec::from($fields, new DateTimeZone('UTC'));
        if ($spec instanceof InvalidRule) {
            throw new RuntimeException('Invalid reminder timing.');
        }
        $row['spec'] = $spec;
        /**
         * @var array{
         *    id:string,source:string,key:string,spec:ReminderSpec,day:string,revision:int,
         *    sourceRevision:int,status:string,next:?int,snooze:?int,repeat:bool,completed:list<string>,
         *    alerted?:bool,closing?:bool
         * } $row
         */
        return new self(...$row);
    }

    public function occurrence(): string
    {
        return $this->day . '@' . $this->revision;
    }

    /**
     * The owner is done with this occurrence. A reminder that closes itself is only done with the alert
     * that is out or snoozed: while later ones are to come, the occurrence stays open for them.
     */
    public function done(DateTimeImmutable $now): void
    {
        if ($this->spec->closesItself() && ($this->alerted || $this->snooze !== null)) {
            $warnings = $this->spec->warnings($this->day);
            if ($warnings[array_key_last($warnings)] > $now) {
                $this->snooze = null;
                $this->plan($now, true, repeats: false);
                return;
            }
        }
        $this->finish($now);
    }

    private function finish(DateTimeImmutable $now): void
    {
        $this->completed[] = $this->day;
        $next = $this->spec->following($this->day);
        $this->snooze = null;
        $this->next = null;
        if ($next === null) {
            $this->status = 'DONE';
        } else {
            $this->day = $next;
            $this->plan($now, false);
        }
    }

    public function plan(DateTimeImmutable $now, bool $fired, bool $repeats = true): void
    {
        $this->next = null;
        $this->repeat = false;
        $this->closing = false;
        if ($this->status !== 'OPEN') {
            return;
        }
        if ($this->snooze !== null) {
            $this->next = $this->snooze;
            return;
        }
        $spec = $this->spec;
        $warnings = $spec->warnings($this->day);
        foreach ($warnings as $time) {
            if ($time >= $now && (!$fired || $time > $now)) {
                $this->next = $time->getTimestamp();
                break;
            }
        }
        if (!$fired && $this->next === null) {
            $this->next = $warnings[array_key_last($warnings)]->getTimestamp();
        }
        if ($spec->closesItself() && $this->next === null) {
            // Not before the day of a snoozed alert is over, so the alert can still be answered.
            $today = $now->setTimezone($spec->zone)->format('Y-m-d');
            $this->next = $this->endOf(max($today, $this->day))->getTimestamp();
            $this->closing = true;
        }
        if ($spec->type === 'deadline' && $this->next === null) {
            $today = $now->setTimezone($spec->zone)->format('Y-m-d');
            $daily = Calendar::wall($today . ' 09:00', $spec->zone);
            if ($daily <= $now || $today <= $this->day) {
                $tomorrow = new SafeDate(max($today, $this->day) . ' UTC');
                $daily = Calendar::wall($tomorrow->modify('+1 day')->format('Y-m-d') . ' 09:00', $spec->zone);
            }
            $this->next = $daily->getTimestamp();
        }
        $following = $spec->following($this->day);
        if ($following !== null) {
            $start = $spec->warnings($following)[0]->getTimestamp();
            if ($start < ($this->next ?? PHP_INT_MAX)) {
                $this->next = $start;
                $this->closing = false;
            }
        }
        $repeat = $now->getTimestamp() + 3600;
        if (
            $fired && $repeats && ($spec->raw['sticky'] ?? false) === true
            && $repeat < ($this->next ?? PHP_INT_MAX)
            && ($spec->type !== 'event' || $repeat < $this->eventEnd())
        ) {
            $this->next = $repeat;
            $this->repeat = true;
            $this->closing = false;
        }
    }

    private function eventEnd(): int
    {
        return ($this->spec->time === null ? $this->endOf($this->day) : $this->spec->due($this->day))
            ->getTimestamp();
    }

    private function endOf(string $day): DateTimeImmutable
    {
        return Calendar::wall($day . ' 23:59:59', $this->spec->zone);
    }

    public function fire(DateTimeImmutable $now): ?Notification
    {
        $slot = $this->next;
        if ($slot === null || $slot > $now->getTimestamp() || $this->status !== 'OPEN') {
            return null;
        }
        if ($this->closing) {
            $this->finish($now);
            $this->alerted = false;
            ++$this->revision;
            return null;
        }
        $spec = $this->spec;
        $repeat = $this->repeat;
        $this->snooze = null;
        // Jump directly over old recurrences. Only future dates with advance warnings remain.
        $today = $now->setTimezone($spec->zone)->format('Y-m-d');
        $bound = min($spec->until ?? $today, $today);
        if ($spec->repeat !== null && $this->day < $bound) {
            $last = $spec->repeat->seek(new SafeDate("$bound 12:00 UTC"), new DateTimeZone('UTC'), true);
            $day = $last?->format('Y-m-d');
            if ($day !== null && $day > $this->day && $spec->warnings($day)[0] <= $now) {
                $this->day = $day;
                $repeat = false;
            }
        }
        while (($next = $spec->following($this->day)) !== null && $spec->warnings($next)[0] <= $now) {
            $this->day = $next;
            $repeat = false;
        }
        foreach ($spec->warnings($this->day) as $warning) {
            if ($warning <= $now && $warning->getTimestamp() >= $slot) {
                $repeat = false;
            }
        }
        $this->plan($now, true);
        ++$this->revision;
        if ($repeat && $spec->type === 'event' && $now->getTimestamp() >= $this->eventEnd()) {
            return null;
        }
        $raw = $spec->raw;
        $age = is_int($raw['ageFrom'] ?? null) ? ' · age ' . ((int)substr($this->day, 0, 4) - $raw['ageFrom']) : '';
        $late = $now->getTimestamp() - $slot > 120 ? ' (late)' : '';
        $text = trim($this->day . ' ' . ($spec->time ?? '')) . $age . $late;
        $occurrence = rawurlencode($this->occurrence());
        $snooze = Duration::from($raw['snooze'] ?? null) ?? Duration::days(1);
        $expiresIn = Duration::from($raw['expiresIn'] ?? null);
        $base = "/automations/reminders/$this->id";
        $this->alerted = true;
        return new Notification(
            $this->id,
            "reminder:$this->id:$this->day:$slot:$this->revision",
            $spec->title,
            $text,
            is_string($raw['link'] ?? null) ? $raw['link'] : $base,
            Urgency::from(is_string($raw['urgency'] ?? null) ? $raw['urgency'] : 'normal'),
            $repeat ? 'push' : (is_string($raw['channels'] ?? null) ? $raw['channels'] : null),
            ($repeat ? Duration::seconds(3600) : $expiresIn)?->after($now)->format(DATE_ATOM),
            "reminder:$this->id",
            ($raw['sticky'] ?? false) === true,
            $repeat,
            [
                ['title' => 'Done', 'link' => "$base/done?occurrence=$occurrence"],
                [
                    'title' => 'Snooze ' . $snooze->asString(),
                    'link' => "$base/snooze?occurrence=$occurrence&for=" . rawurlencode($snooze->asString()),
                ],
            ]
        );
    }

    /**
     * The reminder was answered (`Done`, `Snoozed` or `Cancelled`): the withdrawal of its alert, if one
     * was requested since the last answer and the answer did not come from the notification itself.
     * Either way no alert is out any more.
     */
    public function answered(string $answer, ?DateTimeImmutable $now, bool $fromNotification): ?Withdrawal
    {
        $alerted = $this->alerted;
        $this->alerted = false;
        if (!$alerted || $fromNotification) {
            return null;
        }
        $text = null;
        if ($answer === 'Snoozed' && $this->snooze !== null && $now !== null) {
            $until = $now->setTimestamp($this->snooze)->setTimezone($this->spec->zone);
            $sameDay = $until->format('Y-m-d') === $now->setTimezone($this->spec->zone)->format('Y-m-d');
            $text = 'Snoozed until ' . $until->format($sameDay ? 'H:i' : 'D j M H:i');
        }
        return new Withdrawal(
            $this->id,
            "withdraw:reminder:$this->id:$this->revision",
            "reminder:$this->id",
            "$answer: " . $this->spec->title,
            $text
        );
    }

    /** @return array<string,mixed> */
    public function view(?string $date = null): array
    {
        $day = $date ?? $this->day;
        return [
            'id' => $this->id,
            'title' => $this->spec->title,
            'source' => $this->source,
            'key' => $this->key,
            'revision' => $this->revision,
            'sourceRevision' => $this->sourceRevision,
            'date' => $day,
            'occurrence' => $day . '@' . $this->revision,
            'dueAt' => $this->spec->due($day)->format('Y-m-d\TH:i:s.v\Z'),
            'status' => in_array($day, $this->completed, true) ? 'DONE' : $this->status,
            'link' => $this->spec->raw['link'] ?? null, 'definition' => $this->spec->raw,
            'nextAlert' => $this->next === null || $this->closing || $this->day !== $day
                ? null : gmdate('Y-m-d\TH:i:s.v\Z', $this->next),
            'snoozedUntil' => $this->snooze === null || $day !== $this->day
                ? null : gmdate('Y-m-d\TH:i:s.v\Z', $this->snooze),
        ];
    }
}
