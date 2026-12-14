<?php

declare(strict_types=1);

namespace App\Presentation\Http\Operations;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Turnout\Http\Respond;
use Turnout\Http\Routing\Matched;
use Turnout\Http\Routing\Route;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

/**
 * GET /mcp-tools/admin.graphql: the service's tool file (`mcp-tools/admin.graphql`), which the
 * platform's bin/compose-schema collects for its MCP servers (personal-hub contract/mcp-tools.md).
 * The label `personal-hub.mcp-tools` names the variants served.
 */
final readonly class McpToolsEndpoint
{
    public function __construct(private Respond $respond)
    {
    }

    /** @return Pipeline<ServerRequestInterface, ResponseInterface, NotAccepted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(ServerRequestInterface::class, 'MCP tools endpoint')
            ->pipe(Route::get('/mcp-tools/admin.graphql'))
            ->pipe(fn (Matched $matched): ResponseInterface => $this->respond->file(
                dirname(__DIR__, 4) . '/mcp-tools/admin.graphql',
                'application/graphql; charset=utf-8',
            ));
    }
}
