<?php

declare(strict_types=1);

namespace App\Presentation\Http\GraphQL;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Turnout\Http\Routing\Route;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

/**
 * POST /graphql/admin: the admin subgraph (gateway-admin and gateway-mcp call it; they check the
 * login, so there is no login code here). The request read as a GraphQL request, executed, the
 * result answered as JSON (GraphQL's own errors inside it, with 200).
 */
final readonly class AdminGraphQLEndpoint
{
    /** @return Pipeline<ServerRequestInterface, ResponseInterface, NotAccepted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(ServerRequestInterface::class, 'Admin GraphQL endpoint')
            ->pipe(Route::post('/graphql/admin'))
            ->pipe(ReadGraphQLRequest::class)
            ->pipe(ExecuteAdmin::class)
            ->pipeError(AnswerNoGraphQLRequest::class);
    }
}
