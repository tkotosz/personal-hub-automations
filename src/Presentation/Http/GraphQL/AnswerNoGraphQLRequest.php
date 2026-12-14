<?php

declare(strict_types=1);

namespace App\Presentation\Http\GraphQL;

use Psr\Http\Message\ResponseInterface;
use Turnout\Http\Respond;

/** 400, in GraphQL's own shape: `{"errors": [{"message": "Expected a JSON body with a \"query\" string."}]}`. */
final readonly class AnswerNoGraphQLRequest
{
    public function __construct(private Respond $respond)
    {
    }

    public function __invoke(NoGraphQLRequest $error): ResponseInterface
    {
        return $this->respond->json(400, ['errors' => [['message' => 'Expected a JSON body with a "query" string.']]]);
    }
}
