<?php

declare(strict_types=1);

namespace App\Presentation\Http;

use App\Presentation\Http\GraphQL\AdminGraphQLEndpoint;
use App\Presentation\Http\Operations\HealthEndpoint;
use App\Presentation\Http\Operations\McpToolsEndpoint;
use App\Presentation\Http\Operations\MetricsEndpoint;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Turnout\Application;
use Turnout\Http\NoSuchRoute;
use Turnout\Http\ServerError;
use Turnout\Pipeline\Pipeline;

/**
 * The service over HTTP, on the platform's network only (the gateways reach it; no route from
 * outside): its GraphQL subgraph, its tool file, and the contract's operations endpoints; then a
 * request no route takes (404), and an exception (500).
 */
final readonly class Api implements Application
{
    /** @return Pipeline<ServerRequestInterface, ResponseInterface, never> */
    public function pipeline(): Pipeline
    {
        return Pipeline::for(ServerRequestInterface::class, 'automations')
            ->pipe(Pipeline::choose(
                AdminGraphQLEndpoint::class,
                McpToolsEndpoint::class,
                HealthEndpoint::class,
                MetricsEndpoint::class,
            ))
            ->pipeError(NoSuchRoute::class)
            ->pipeError(ServerError::class);
    }
}
