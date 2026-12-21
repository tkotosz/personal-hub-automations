<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * What starts a rule: an event of a type (`activities.activity.imported`), a schedule, or by
 * hand only (with the inputs a run by hand must give). Any rule can also be run by hand.
 */
final readonly class Trigger
{
    /** @param list<string> $inputs the inputs a run by hand gives (`trigger.inputs.<name>`) */
    private function __construct(
        public TriggerKind $kind,
        public ?string $event,
        public ?Timing $schedule,
        public array $inputs,
        /** @var array<string,string> */
        public array $types = [],
    ) {
    }

    public static function event(string $type): self
    {
        return new self(TriggerKind::Event, $type, null, []);
    }

    public static function schedule(Timing $schedule): self
    {
        return new self(TriggerKind::Schedule, null, $schedule, []);
    }

    /** @param list<string> $inputs
     * @param array<string,string> $types
     */
    public static function manual(array $inputs, array $types = []): self
    {
        return new self(TriggerKind::Manual, null, null, $inputs, $types);
    }
}
