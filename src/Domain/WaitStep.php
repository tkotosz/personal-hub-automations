<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * `wait`: until one of the events arrives (the first that matches), at most `timeout`; its
 * result is that event. A run waiting longer fails. Events are eligible from run start or the last consumed match.
 */
final readonly class WaitStep implements Step
{
    /**
     * @param list<Condition> $if
     * @param non-empty-list<WaitFor> $events
     */
    public function __construct(public string $id, public array $if, public array $events, public Duration $timeout)
    {
    }
}
