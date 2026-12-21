<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;

final readonly class Timing
{
    private function __construct(
        public ?DateTimeImmutable $at,
        private ?Calendar $cron,
        private ?Duration $interval,
        private ?DateTimeImmutable $anchor,
        private ?DateTimeZone $zone,
        public string $missed,
        public ?Duration $expiry,
    ) {
    }

    public static function from(mixed $raw): ?self
    {
        if (!is_array($raw)) {
            return null;
        }
        $legacy = Schedule::from($raw['every'] ?? null, $raw['at'] ?? null);
        if ($legacy !== null && array_key_exists('cron', $raw)) {
            return null;
        }
        if ($legacy !== null) {
            $raw['cron'] = $legacy->minute . ' ' . ($legacy->daily ? $legacy->hour : '*') . ' * * *';
            unset($raw['every'], $raw['at']);
        }
        if (in_array(null, $raw, true)) {
            return null;
        }
        $missed = $raw['missed'] ?? 'latest';
        $expiry = Duration::from($raw['expiry'] ?? null);
        $zone = Calendar::zone($raw['zone'] ?? null);
        $anchor = Calendar::instant($raw['anchor'] ?? null);
        $at = Calendar::instant($raw['at'] ?? null);
        $cron = Calendar::from($raw['cron'] ?? null);
        $interval = Duration::from($raw['every'] ?? null);
        $keys = $cron !== null ? ['cron', 'zone'] : ($interval !== null ? ['every', 'anchor'] : ['at']);
        if (
            array_diff(array_keys($raw), [...$keys, 'missed', 'expiry']) !== []
            || !in_array($missed, ['latest', 'skip', 'replay'], true)
            || (isset($raw['expiry']) && $expiry === null)
            || (isset($raw['anchor']) && $anchor === null)
            || (isset($raw['zone']) && $zone === null)
            || ($interval !== null && ($interval->seconds < 60 || $interval->seconds > 366 * 86400))
            || ($at === null && $cron === null && $interval === null)
        ) {
            return null;
        }
        return new self($at, $cron, $interval, $anchor, $zone, $missed, $expiry);
    }

    public function first(DateTimeImmutable $now, DateTimeZone $zone): ?DateTimeImmutable
    {
        if ($this->interval !== null && $this->anchor !== null) {
            if ($this->anchor >= $now) {
                return $this->anchor;
            }
            $elapsed = $now->getTimestamp() - $this->anchor->getTimestamp();
            return $now->setTimestamp($now->getTimestamp()
                + $this->interval->seconds - $elapsed % $this->interval->seconds);
        }
        return $this->at ?? $this->next($now->setTimestamp($now->getTimestamp()), $zone);
    }

    public function next(DateTimeImmutable $after, DateTimeZone $zone): ?DateTimeImmutable
    {
        return $this->interval?->after($after) ?? $this->cron?->seek($after, $this->zone ?? $zone);
    }

    /** @return array{list<DateTimeImmutable>,?DateTimeImmutable,?string} */
    public function due(DateTimeImmutable $first, DateTimeImmutable $now, DateTimeZone $zone): array
    {
        $slot = $first;
        $slots = [];
        $warning = null;
        if ($this->missed === 'replay') {
            while ($slot !== null && $slot <= $now && count($slots) < 10) {
                $slots[] = $slot;
                $slot = $this->next($slot, $zone);
            }
            if ($slot !== null && $slot <= $now) {
                $warning = 'Replay capped at 10. Additional missed slots skipped.';
            }
        }
        if ($slot !== null && $slot <= $now) {
            $seconds = $this->interval?->seconds;
            $latest = $seconds === null ? ($this->cron?->seek($now, $this->zone ?? $zone, true) ?? $first)
                : $first->setTimestamp($now->getTimestamp()
                    - ($now->getTimestamp() - $first->getTimestamp()) % $seconds);
            if ($this->missed !== 'replay') {
                if ($this->missed === 'skip' && $latest->getTimestamp() + 60 <= $now->getTimestamp()) {
                    $warning = 'Missed slot skipped.';
                } else {
                    $slots[] = $latest;
                }
            }
            $slot = $this->next($latest, $zone);
        }
        $active = array_filter($slots, fn (DateTimeImmutable $s): bool =>
            $this->expiry === null || $this->expiry->after($s) > $now);
        if ($active !== $slots) {
            $warning .= ' Expired slots skipped.';
        }
        return [array_values($active), $slot, $warning];
    }
}
