<?php

declare(strict_types=1);

namespace App\Application\TakeEvent\Data;

/**
 * The command: an event from the hub, as a rule sees it (`trigger.…`, a wait's result): its id,
 * type, source, subject, time and data.
 */
final readonly class EventArrived
{
    public function __construct(
        public string $id,
        public string $type,
        public string $source,
        public ?string $subject,
        public string $time,
        public mixed $data,
    ) {
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        return [
            'kind' => 'event',
            'id' => $this->id,
            'type' => $this->type,
            'source' => $this->source,
            'subject' => $this->subject,
            'time' => $this->time,
            'data' => $this->data,
        ];
    }
}
