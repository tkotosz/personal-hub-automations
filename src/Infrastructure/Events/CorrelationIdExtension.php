<?php

declare(strict_types=1);

namespace App\Infrastructure\Events;

use PersonalHub\Sdk\Correlation\CorrelationId;
use Tkotosz\CloudEventsOutbox\ExtensionProvider;

/** The request's correlation id on the events it records (`correlationid`), so they are found with its log lines. */
final readonly class CorrelationIdExtension implements ExtensionProvider
{
    public function __construct(private CorrelationId $correlationId)
    {
    }

    public function extensions(): array
    {
        return ['correlationid' => $this->correlationId->current()];
    }
}
