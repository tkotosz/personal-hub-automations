<?php

declare(strict_types=1);

namespace App\Domain;

use function Safe\preg_match;

/** One input of a tool operation: its variable's name, GraphQL type (`ID!`), whether it must be given. */
final readonly class ToolInput
{
    public function __construct(public string $name, public string $type, public bool $required)
    {
    }

    public function accepts(mixed $value, bool $template = false): bool
    {
        if ($template && is_string($value) && preg_match(Values::ONLY_A_REFERENCE, $value) === 1) {
            return true;
        }
        if ($value === null) {
            return !str_ends_with($this->type, '!');
        }
        $type = rtrim($this->type, '!');
        if (str_starts_with($type, '[')) {
            $item = new self($this->name, substr($type, 1, -1), false);
            return is_array($value) && array_is_list($value)
                && array_all($value, fn (mixed $v): bool => $item->accepts($v, $template));
        }
        return match ($type) {
            'Boolean' => is_bool($value),
            'Int' => is_int($value) && $value >= -2147483648 && $value <= 2147483647,
            'Float' => is_float($value) || is_int($value),
            'String' => is_string($value),
            'ID' => is_int($value) || is_string($value),
            'JSON' => true,
            default => str_ends_with($type, 'Input') ? is_array($value) : is_string($value),
        };
    }
}
