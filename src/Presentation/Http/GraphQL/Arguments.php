<?php

declare(strict_types=1);

namespace App\Presentation\Http\GraphQL;

use Safe\Exceptions\UrlException;

use function Safe\base64_decode;
use function Safe\preg_match;

/** A resolver's arguments read with their types: GraphQL has checked them, PHP does not know it. */
final readonly class Arguments
{
    /** @param array<array-key, mixed> $args */
    public static function string(array $args, string $name): ?string
    {
        return is_string($args[$name] ?? null) ? $args[$name] : null;
    }

    /** @param array<array-key, mixed> $args */
    public static function id(array $args): string
    {
        return self::string($args, 'id') ?? '';
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array<string, mixed>
     */
    public static function input(array $args): array
    {
        $named = [];
        foreach (is_array($args['input'] ?? null) ? $args['input'] : [] as $key => $value) {
            $named[(string) $key] = $value;
        }

        return $named;
    }

    /**
     * `first` (default 20, at most 100) and the offset `after` stands for (its own cursor: the
     * offset, base64; anything else starts from the first).
     *
     * @param array<array-key, mixed> $args
     * @return array{positive-int, non-negative-int}
     */
    public static function paging(array $args): array
    {
        $first = is_int($args['first'] ?? null) ? $args['first'] : 20;
        try {
            $after = base64_decode(self::string($args, 'after') ?? '', true);
        } catch (UrlException) {
            $after = '';
        }
        $offset = preg_match('/^offset:([0-9]{1,9})$/', $after, $parts) === 1 ? (int) ($parts[1] ?? 0) : 0;

        return [max(1, min(100, $first)), max(0, $offset)];
    }

    public static function cursor(int $offset): string
    {
        return base64_encode("offset:$offset");
    }
}
