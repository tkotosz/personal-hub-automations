<?php

declare(strict_types=1);

namespace App\Domain;

/** Local actions: stop or maintain a reminder. */
final readonly class ActionStep implements Step
{
    /** @param list<Condition> $if
     * @param array<string,mixed>|null $reminder
     */
    public function __construct(public string $id, public array $if, public ?array $reminder)
    {
    }
}
