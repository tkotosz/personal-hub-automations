<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use InvalidArgumentException;
use PDO;
use Safe\Exceptions\UrlException;

use function Safe\parse_url;

/**
 * The service's PostgreSQL database, from the URL the platform gives it (`DATABASE_URL`,
 * `postgresql://<user>:<password>@<host>:5432/<database>`, written by personal-hub's
 * bin/add-service): errors as exceptions, rows as arrays.
 */
final readonly class Connection
{
    /** @throws InvalidArgumentException when the URL is not a PostgreSQL one */
    public static function fromUrl(string $url): PDO
    {
        try {
            $parts = parse_url($url);
        } catch (UrlException) {
            $parts = [];
        }
        $scheme = $parts['scheme'] ?? '';
        if (!in_array($scheme, ['postgresql', 'postgres'], true) || !isset($parts['host'], $parts['path'])) {
            throw new InvalidArgumentException(
                'DATABASE_URL is not a PostgreSQL URL (postgresql://user:password@host:5432/database)',
            );
        }

        return new PDO(
            sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $parts['host'],
                $parts['port'] ?? 5432,
                ltrim($parts['path'], '/'),
            ),
            rawurldecode($parts['user'] ?? ''),
            rawurldecode($parts['pass'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
    }
}
