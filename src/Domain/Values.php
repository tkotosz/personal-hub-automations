<?php

declare(strict_types=1);

namespace App\Domain;

use DateMalformedStringException;
use DateTimeImmutable;
use Safe\DateTimeImmutable as SafeDateTime;

use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\preg_replace_callback;

/**
 * What a run knows: the trigger (`trigger.…`), the earlier steps' results (`steps.<id>.…`) and
 * the run itself (`run.id`). A rule refers to them as `{{ path }}` in any text: a text that is
 * only one reference takes the value as it is (a number, a list); a reference inside a longer
 * text is written into it. A path that leads nowhere is null.
 */
final readonly class Values
{
    public const string REFERENCE = '/\{\{\s*([A-Za-z0-9_.\-]+)\s*\}\}/';
    public const string ONLY_A_REFERENCE = '/^\{\{\s*([A-Za-z0-9_.\-]+)\s*\}\}$/';

    /** @param array<array-key, mixed> $context */
    public function __construct(public array $context)
    {
    }

    /** These values and one more step's result. */
    public function with(string $step, mixed $result): self
    {
        $context = $this->context;
        $steps = is_array($context['steps'] ?? null) ? $context['steps'] : [];
        $steps[$step] = $result;
        $context['steps'] = $steps;

        return new self($context);
    }

    /** The value at a dotted path (`steps.render.renderVideo.render.id`; list items by number). */
    public function at(string $path): mixed
    {
        $value = $this->context;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /** The value with every reference in it replaced (in lists and maps too). */
    public function resolve(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->resolve(...), $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match(self::ONLY_A_REFERENCE, $value, $only) === 1) {
            return $this->at($only[1] ?? '');
        }

        return preg_replace_callback(
            self::REFERENCE,
            fn (array $reference): string => self::text(
                $this->at(is_string($reference[1] ?? null) ? $reference[1] : ''),
            ),
            $value,
        );
    }

    /**
     * The value as it can be shown now: a reference that leads somewhere is replaced, one that does not
     * (a step still to come) stays as written.
     */
    public function shown(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->shown(...), $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        if (preg_match(self::ONLY_A_REFERENCE, $value, $only) === 1) {
            return $this->at($only[1] ?? '') ?? $value;
        }

        return preg_replace_callback(
            self::REFERENCE,
            function (array $reference): string {
                $known = $this->at(is_string($reference[1] ?? null) ? $reference[1] : '');

                return $known === null ? (is_string($reference[0]) ? $reference[0] : '') : self::text($known);
            },
            $value,
        );
    }

    /**
     * Whether every condition holds.
     *
     * @param list<Condition> $conditions
     */
    public function hold(array $conditions, DateTimeImmutable $now): bool
    {
        foreach ($conditions as $condition) {
            if (!$this->holds($condition, $now)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> the paths a value refers to, in lists and maps too */
    public static function references(mixed $value): array
    {
        if (is_array($value)) {
            return array_merge(...array_values(array_map(self::references(...), $value)), ...[[]]);
        }
        if (!is_string($value)) {
            return [];
        }
        preg_match_all(self::REFERENCE, $value, $found);

        return $found[1];
    }

    /** Equal as a rule means it: numbers by value (`5` and `"5"`), anything else exactly. */
    public static function same(mixed $one, mixed $other): bool
    {
        if (is_numeric($one) && is_numeric($other)) {
            return (float) $one === (float) $other;
        }

        return $one === $other;
    }

    private function holds(Condition $condition, DateTimeImmutable $now): bool
    {
        $value = $this->resolve($condition->value);
        $operand = $this->resolve($condition->operand);

        return match ($condition->operator) {
            Operator::Equals => self::same($value, $operand),
            Operator::NotEquals => !self::same($value, $operand),
            Operator::In => is_array($operand) && self::oneOf($value, $operand),
            Operator::NotIn => is_array($operand) && !self::oneOf($value, $operand),
            Operator::Exists => ($value !== null && $value !== '' && $value !== []) === ($operand !== false),
            Operator::HasAny => is_array($value) && is_array($operand)
                && array_any($operand, static fn (mixed $v): bool => self::oneOf($v, $value)),
            Operator::HasPhrase, Operator::LacksPhrase => is_string($value) && is_array($operand)
                && self::phrase($value, $operand) === ($condition->operator === Operator::HasPhrase),
            Operator::Matches => is_string($value) && is_string($operand) && self::matches($value, $operand),
            Operator::Contains => is_array($value)
                ? self::oneOf($operand, $value)
                : is_string($value) && is_scalar($operand) && str_contains($value, (string) $operand),
            Operator::GreaterThan => (self::compare($value, $operand) ?? 0) > 0,
            Operator::LessThan => (self::compare($value, $operand) ?? 0) < 0,
            Operator::Within => self::since($value, $operand, $now) === true,
            Operator::OlderThan => self::since($value, $operand, $now) === false,
        };
    }

    /** Case-insensitive whole text. Only * is special. Match literal parts in order, without regex backtracking. */
    /** Match whole phrases with punctuation and other separators treated alike.
     * @param array<array-key,mixed> $phrases
     */
    private static function phrase(string $text, array $phrases): bool
    {
        $normalize = static fn (string $s): string =>
            trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s)));
        $words = ' ' . $normalize($text) . ' ';
        foreach ($phrases as $phrase) {
            if (
                is_string($phrase) && $normalize($phrase) !== ''
                && str_contains($words, ' ' . $normalize($phrase) . ' ')
            ) {
                return true;
            }
        }

        return false;
    }

    private static function matches(string $value, string $pattern): bool
    {
        $text = mb_strtolower($value);
        $parts = explode('*', mb_strtolower($pattern));
        $prefix = array_shift($parts);
        if ($parts === []) {
            return $text === $prefix;
        }
        $suffix = array_pop($parts);
        if (!str_starts_with($text, $prefix) || !str_ends_with($text, $suffix)) {
            return false;
        }
        $offset = strlen($prefix);
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $at = strpos($text, $part, $offset);
            if ($at === false) {
                return false;
            }
            $offset = $at + strlen($part);
        }

        return $offset <= strlen($text) - strlen($suffix);
    }

    /** @param array<array-key, mixed> $list */
    private static function oneOf(mixed $value, array $list): bool
    {
        foreach ($list as $item) {
            if (self::same($value, $item)) {
                return true;
            }
        }

        return false;
    }

    /** -1, 0 or 1 for two numbers or two times; null when they are neither. */
    private static function compare(mixed $one, mixed $other): ?int
    {
        if (is_numeric($one) && is_numeric($other)) {
            return (float) $one <=> (float) $other;
        }
        $first = self::time($one);
        $second = self::time($other);

        return $first === null || $second === null ? null : $first <=> $second;
    }

    /** Whether the time is within the duration before now; null when either is none. */
    private static function since(mixed $time, mixed $duration, DateTimeImmutable $now): ?bool
    {
        $time = self::time($time);
        $duration = Duration::from($duration);

        return $time === null || $duration === null ? null : $time >= $duration->before($now);
    }

    /** A time written as ISO 8601 (`2026-12-15T06:30:00Z`), or null. */
    public static function time(mixed $value): ?DateTimeImmutable
    {
        if (
            !is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value) !== 1
        ) {
            return null;
        }
        try {
            return new SafeDateTime($value);
        } catch (DateMalformedStringException) {
            return null;
        }
    }

    /** A value written into a text: as it is, `true`/`false`, nothing for null, JSON for a list. */
    private static function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }
}
