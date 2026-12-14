<?php

declare(strict_types=1);

namespace App\Presentation\Http\GraphQL;

use Psr\Http\Message\ResponseInterface;
use Turnout\Http\Respond;

/** The request executed on the admin subgraph, its result (data and errors) answered as JSON with 200. */
final readonly class ExecuteAdmin
{
    public function __construct(private AdminSubgraph $admin, private Respond $respond)
    {
    }

    public function __invoke(GraphQLRequest $request): ResponseInterface
    {
        return $this->respond->json(
            200,
            $this->admin->subgraph()->execute($request->query, $request->variables, $request->operationName),
        );
    }
}
