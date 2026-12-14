<?php

declare(strict_types=1);

namespace App\Infrastructure;

use DateTimeImmutable;

/** A UUID version 7 (RFC 9562): the Unix time in milliseconds, then random bits; ordered by time. */
final readonly class Uuid7
{
    /** @return non-empty-string */
    public static function at(DateTimeImmutable $time): string
    {
        $milliseconds = intdiv((int) $time->format('Uu'), 1000);
        $bytes = substr(pack('J', $milliseconds), 2) . random_bytes(10);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20),
        );
    }
}
