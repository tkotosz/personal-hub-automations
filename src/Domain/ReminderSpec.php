<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Safe\DateTimeImmutable as SafeDate;

use function Safe\preg_match;

final readonly class ReminderSpec
{
    /** @param array<string,mixed> $raw */
    private function __construct(
        public array $raw,
        public string $title,
        public string $date,
        public ?string $time,
        public DateTimeZone $zone,
        public string $type,
        public ?Calendar $repeat,
        public ?string $until,
    ) {
    }

    private static function time(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value) === 1;
    }

    /** @param array<string,mixed> $raw
     * @return list<RuleProblem>
     */
    public static function problems(array $raw, bool $template = false): array
    {
        $errors = [];
        $checks = [
            'title' => static fn (mixed $v): bool => is_string($v) && trim($v) !== '' && mb_strlen($v) <= 100,
            'date' => Calendar::date(...), 'time' => self::time(...),
            'zone' => static fn (mixed $v): bool => Calendar::zone($v) !== null,
            'type' => static fn (mixed $v): bool => in_array($v, ['at', 'event', 'deadline'], true),
            'repeat' => static fn (mixed $v): bool => is_string($v) && Calendar::from("0 12 $v") !== null,
            'until' => Calendar::date(...),
            'ageFrom' => static fn (mixed $v): bool => is_int($v) && $v > 0 && $v <= 9999,
            'sticky' => is_bool(...), 'closesItself' => is_bool(...),
            'context' => is_string(...), 'key' => is_string(...),
            'link' => Notification::link(...), 'channels' => Notification::channel(...),
            'urgency' => static fn (mixed $v): bool => is_string($v) && Urgency::tryFrom($v) !== null,
            'expiresIn' => static fn (mixed $v): bool => Duration::from($v) !== null,
            'snooze' => static fn (mixed $v): bool => Duration::from($v) !== null,
            'steps' => static fn (mixed $v): bool => is_array($v) && array_is_list($v)
                && count($v) > 0 && count($v) <= 50
                && array_all($v, static fn (mixed $s): bool => is_array($s)
                    && array_diff(array_keys($s), ['days', 'at', 'minutes']) === []
                    && (isset($s['minutes']) ? count($s) === 1 && is_int($s['minutes'])
                        && $s['minutes'] >= 0 && $s['minutes'] <= 525600
                        : is_int($s['days'] ?? null) && $s['days'] >= 0 && $s['days'] <= 365
                            && self::time($s['at'] ?? null))),
        ];
        foreach ($raw + ['title' => null, 'date' => null] as $key => $value) {
            if (
                !isset($checks[$key]) || (!($template && is_string($value)
                && preg_match(Values::ONLY_A_REFERENCE, $value) === 1) && !$checks[$key]($value))
            ) {
                $errors[] = new RuleProblem([$key], "Invalid reminder field $key.");
            }
        }
        if (
            Calendar::date($raw['until'] ?? null) && Calendar::date($raw['date'] ?? null)
            && ($raw['until'] ?? '') < ($raw['date'] ?? '')
        ) {
            $errors[] = new RuleProblem(['until'], 'End precedes the first occurrence.');
        }
        if (Privacy::clean($raw) !== $raw) {
            $errors[] = new RuleProblem([], 'Do not supply credentials.');
        }
        return $errors;
    }

    /** @param array<string,mixed> $raw */
    public static function from(array $raw, DateTimeZone $zone): self|InvalidRule
    {
        $errors = self::problems($raw);
        if ($errors !== []) {
            return new InvalidRule($errors);
        }
        /**
         * @var array{
         *    title:string,date:string,time?:string,zone?:string,type?:string,repeat?:string,
         *    until?:string
         * } $raw
         */
        return new self(
            $raw,
            $raw['title'],
            $raw['date'],
            $raw['time'] ?? null,
            Calendar::zone($raw['zone'] ?? null) ?? $zone,
            $raw['type'] ?? 'at',
            isset($raw['repeat']) ? Calendar::from('0 12 ' . $raw['repeat']) : null,
            $raw['until'] ?? null
        );
    }

    /** Whether an occurrence closes when its day is over, and Done answers only the alert that is out. */
    public function closesItself(): bool
    {
        return ($this->raw['closesItself'] ?? false) === true;
    }

    public function due(string $day): DateTimeImmutable
    {
        return Calendar::wall($day . ' ' . ($this->time ?? '09:00'), $this->zone);
    }

    public function following(string $day): ?string
    {
        $next = $this->repeat?->seek(new SafeDate("$day 12:00 UTC"), new DateTimeZone('UTC'))?->format('Y-m-d');
        return $next === null || strlen($next) !== 10 || ($this->until !== null && $next > $this->until)
            ? null : $next;
    }

    /** @return non-empty-list<DateTimeImmutable> */
    public function warnings(string $day): array
    {
        $date = new SafeDate("$day UTC");
        $steps = $this->raw['steps'] ?? match ($this->type) {
            'deadline' => [
                ...array_map(static fn (int $d): array => ['days' => $d, 'at' => '09:00'], [14, 7, 3, 2, 1, 0]),
                ['days' => 0, 'at' => '13:00'], ['days' => 0, 'at' => '17:00'],
            ],
            'event' => $this->time === null ? [['days' => 3, 'at' => '09:00'], ['days' => 0, 'at' => '08:00']]
                : [['days' => 1, 'at' => '18:00'], ['minutes' => 60]],
            default => [['minutes' => 0]],
        };
        /** @var non-empty-list<array{minutes:int}|array{days:int,at:string}> $steps */
        $times = [];
        foreach ($steps as $step) {
            $times[] = isset($step['minutes']) ? $this->due($day)->modify("-{$step['minutes']} minutes")
                : Calendar::wall($date->modify("-{$step['days']} days")->format('Y-m-d')
                    . ' ' . $step['at'], $this->zone);
        }
        sort($times);
        return $times;
    }
}
