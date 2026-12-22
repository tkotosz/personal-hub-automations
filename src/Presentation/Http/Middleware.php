<?php

declare(strict_types=1);

namespace App\Presentation\Http;

use PersonalHub\Sdk\Actor\ActorMiddleware;
use PersonalHub\Sdk\Correlation\CorrelationIdMiddleware;
use Turnout\Http\Middlewares;

/**
 * The PSR-15 middleware every request goes through first: the correlation id (`x-correlation-id`
 * from the gateway, or a new one) kept for the log lines and the events of the request, and who
 * sends it (`x-hub-client`) for its events. Tracing needs none: OpenTelemetry's PSR-15
 * instrumentation wraps the kernel's handler.
 */
final readonly class Middleware implements Middlewares
{
    public function middlewares(): array
    {
        return [CorrelationIdMiddleware::class, ActorMiddleware::class];
    }
}
