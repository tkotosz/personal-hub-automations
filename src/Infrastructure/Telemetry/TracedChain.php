<?php

declare(strict_types=1);

namespace App\Infrastructure\Telemetry;

use App\Domain\Chain;
use Closure;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use Throwable;

/** The chain as OpenTelemetry's trace: the work inside a chain is a span in that trace. */
final readonly class TracedChain implements Chain
{
    public function __construct(private TracerInterface $tracer)
    {
    }

    public function current(): ?string
    {
        $carrier = [];
        TraceContextPropagator::getInstance()->inject($carrier);
        /** @var array<string, string> $carrier the propagator writes header names and values */

        return $carrier['traceparent'] ?? null;
    }

    public function within(?string $trace, Closure $work): mixed
    {
        // on the root context: the span current now (a worker's round) is no part of the chain
        $parent = $trace === null ? Context::getRoot() : TraceContextPropagator::getInstance()
            ->extract(['traceparent' => $trace], context: Context::getRoot());
        $span = $this->tracer->spanBuilder('run of a rule')->setParent($parent)->startSpan();
        $scope = $span->activate();
        try {
            return $work();
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
            throw $exception;
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
