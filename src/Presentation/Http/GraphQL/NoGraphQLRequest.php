<?php

declare(strict_types=1);

namespace App\Presentation\Http\GraphQL;

use Turnout\Pipeline\DomainError;

/** A body that is no GraphQL request: not JSON, or without a `query` string. */
final readonly class NoGraphQLRequest implements DomainError
{
}
