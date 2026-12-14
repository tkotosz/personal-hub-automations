<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * One event a `wait` step waits for: its type, and the fields that must have given values
 * (`data.jobId`: the event's `data.jobId`; also `subject`, `source`). The values may be references,
 * resolved when the wait starts.
 */
final readonly class WaitFor
{
    /** @param array<string, mixed> $match */
    public function __construct(public string $event, public array $match)
    {
    }

    /**
     * Whether the event is this one: its type, and every field matched.
     *
     * @param array<string, mixed> $event the event as a run keeps it (type, id, source, subject, time, data)
     */
    public function matches(array $event, Values $values): bool
    {
        if (($event['type'] ?? null) !== $this->event) {
            return false;
        }
        $seen = new Values($event);
        foreach ($this->match as $path => $value) {
            if (!Values::same($seen->at($path), $values->resolve($value))) {
                return false;
            }
        }

        return true;
    }
}
