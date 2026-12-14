<?php

declare(strict_types=1);

namespace App\Presentation\Http\GraphQL;

use JsonException;
use Turnout\Http\Routing\Matched;

/**
 * The GraphQL request read from the JSON body: `query`, and `variables` and `operationName` when
 * sent. Read here, not with `MapRequest`: the variables are any JSON, which the framework's strict
 * input mapping refuses.
 */
final readonly class ReadGraphQLRequest
{
    /** @param Matched<array{}> $matched the route has no parameters */
    public function __invoke(Matched $matched): GraphQLRequest|NoGraphQLRequest
    {
        try {
            $body = json_decode((string) $matched->request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new NoGraphQLRequest();
        }
        if (!is_array($body) || !is_string($body['query'] ?? null)) {
            return new NoGraphQLRequest();
        }
        $variables = $body['variables'] ?? null;
        $operationName = $body['operationName'] ?? null;

        return new GraphQLRequest(
            $body['query'],
            is_array($variables) ? self::named($variables) : null,
            is_string($operationName) ? $operationName : null,
        );
    }

    /**
     * @param array<mixed> $variables
     * @return array<string, mixed>
     */
    private static function named(array $variables): array
    {
        $named = [];
        foreach ($variables as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }
}
