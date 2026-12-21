<?php

declare(strict_types=1);

namespace App\Domain;

use function Safe\preg_match;

final class Privacy
{
    /** @param array<array-key,mixed> $values
     * @return array<array-key,mixed>
     */
    public static function clean(array $values): array
    {
        foreach ($values as $key => $value) {
            if (preg_match('/password|secret|token|authorization|cookie|api[_-]?key/i', (string)$key) === 1) {
                $values[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $values[$key] = self::clean($value);
            }
        }
        return $values;
    }
}
