<?php

declare(strict_types=1);

namespace App\Domain;

use DateInterval;
use DateTimeImmutable;

use function Safe\preg_match;

/** A length of time as a rule writes it: a whole number and a unit, `30s`, `15m`, `2h`, `2d`. */
final readonly class Duration
{
    /** @param positive-int $seconds */
    private function __construct(public int $seconds, private string $text)
    {
    }

    /** The duration, or null when the text is none. */
    public static function from(mixed $text): ?self
    {
        if (!is_string($text) || preg_match('/^([1-9][0-9]{0,5})([smhd])$/', $text, $parts) !== 1) {
            return null;
        }
        $seconds = (int) ($parts[1] ?? 0) * match ($parts[2] ?? 's') {
            's' => 1,
            'm' => 60,
            'h' => 3600,
            default => 86400,
        };

        return $seconds > 0 ? new self($seconds, $text) : null;
    }

    public static function days(int $days): self
    {
        return new self(max(1, $days * 86400), "{$days}d");
    }

    public static function seconds(int $seconds): self
    {
        return new self(max(1, $seconds), max(1, $seconds) . 's');
    }

    public function after(DateTimeImmutable $time): DateTimeImmutable
    {
        return $time->add(new DateInterval("PT{$this->seconds}S"));
    }

    public function before(DateTimeImmutable $time): DateTimeImmutable
    {
        return $time->sub(new DateInterval("PT{$this->seconds}S"));
    }

    public function asString(): string
    {
        return $this->text;
    }
}
