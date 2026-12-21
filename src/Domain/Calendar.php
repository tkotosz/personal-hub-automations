<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Safe\DateTimeImmutable as SafeDate;

use function Safe\preg_match;
use function Safe\preg_split;

/** Numeric five-field cron. Enumerate wall times on a clock without DST, then map to instants. */
final readonly class Calendar
{
    /** @param list<list<int>> $fields */
    private function __construct(private array $fields, private bool $last)
    {
    }

    public static function from(mixed $expression): ?self
    {
        if (!is_string($expression) || strlen($expression) > 160) {
            return null;
        }
        $parts = preg_split('/\s+/', trim($expression));
        if (count($parts) !== 5) {
            return null;
        }
        $fields = [];
        foreach ([[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]] as $i => [$min, $max]) {
            $values = [];
            $part = $parts[$i];
            if ($i === 2 && $part === 'L') {
                $part = '*';
            }
            foreach (explode(',', $part) as $range) {
                if (preg_match('~^(\*|\d{1,2})(?:-(\d{1,2}))?(?:/([1-9]\d?))?$~D', $range, $m) !== 1) {
                    return null;
                }
                if (
                    !isset($m[1]) || ($m[1] === '*' && ($m[2] ?? '') !== '')
                    || ($m[1] !== '*' && isset($m[3]) && $m[2] === '')
                ) {
                    return null;
                }
                $a = $m[1] === '*' ? $min : (int) $m[1];
                $b = ($m[2] ?? '') !== '' ? (int) $m[2] : ($m[1] === '*' ? $max : $a);
                if ($a < $min || $a > $b || $b > $max) {
                    return null;
                }
                for ($v = $a; $v <= $b; $v += (int) ($m[3] ?? 1)) {
                    $values[$i === 4 ? $v % 7 : $v] = true;
                }
            }
            ksort($values);
            $fields[] = array_keys($values);
        }
        $calendar = new self($fields, $parts[2] === 'L');
        return $calendar->seek(new SafeDate('2024-01-01 UTC'), new DateTimeZone('UTC')) === null
            ? null : $calendar;
    }

    public static function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/D', $value) === 1
            && checkdate((int)substr($value, 5, 2), (int)substr($value, 8), (int)substr($value, 0, 4));
    }

    public static function zone(mixed $name): ?DateTimeZone
    {
        return is_string($name) && in_array($name, DateTimeZone::listIdentifiers(), true)
            ? new DateTimeZone($name) : null;
    }

    public static function instant(mixed $text): ?DateTimeImmutable
    {
        if (
            !is_string($text)
            || preg_match('/^\d{4}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d'
                . '(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $text) !== 1
        ) {
            return null;
        }
        if (!self::date(substr($text, 0, 10))) {
            return null;
        }
        $date = new SafeDate($text);
        return $date->format('Y-m-d\TH:i:s') === substr($text, 0, 19) ? $date : null;
    }

    public static function wall(string $local, DateTimeZone $zone): DateTimeImmutable
    {
        $fake = new SafeDate($local, new DateTimeZone('UTC'));
        $stamp = $fake->getTimestamp();
        $transitions = $zone->getTransitions($stamp - 86400, $stamp + 86400);
        $previous = null;
        foreach ($transitions ?: [] as $change) {
            $offset = $change['offset'];
            if ($previous !== null && $stamp >= $change['ts'] + $previous && $stamp < $change['ts'] + $offset) {
                return $fake->setTimestamp($change['ts']);
            }
            $candidate = $fake->setTimestamp($stamp - $offset);
            if ($zone->getOffset($candidate) === $offset) {
                return $candidate;
            }
            $previous = $offset;
        }
        return $fake->setTimestamp($stamp - $zone->getOffset($fake));
    }

    /** Strictly next, or latest at or before the cursor. */
    public function seek(DateTimeImmutable $cursor, DateTimeZone $zone, bool $back = false): ?DateTimeImmutable
    {
        [$minutes, $hours, $days, $months, $week] = $this->fields;
        $date = new SafeDate($cursor->setTimezone($zone)->format('Y-m-d'), new DateTimeZone('UTC'));
        if ($back) {
            $hours = array_reverse($hours);
            $minutes = array_reverse($minutes);
        }
        for ($i = 0; $i < 366 * 9; ++$i, $date = $date->modify($back ? '-1 day' : '+1 day')) {
            $day = $this->last ? $date->format('j') === $date->format('t')
                : in_array((int)$date->format('j'), $days, true);
            $weekday = in_array((int)$date->format('w'), $week, true);
            $both = ($this->last || count($days) < 31) && count($week) < 7;
            if (!in_array((int)$date->format('n'), $months, true) || !($both ? $day || $weekday : $day && $weekday)) {
                continue;
            }
            foreach ($hours as $hour) {
                foreach ($minutes as $minute) {
                    $time = self::wall($date->setTime($hour, $minute)->format('Y-m-d H:i'), $zone);
                    if ($back ? $time <= $cursor : $time > $cursor) {
                        return $time;
                    }
                }
            }
        }
        return null;
    }
}
