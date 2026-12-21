<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

/** The hub's services, called with their tool operations on the platform's network. */
interface Services
{
    /**
     * Runs the tool's operation on its service's admin subgraph, as the owner.
     *
     * @param array<string, mixed> $inputs the operation's variables
     * @throws RuntimeException it could not be run (the service down, GraphQL errors): worth another try
     */
    public function call(Tool $tool, array $inputs, ?string $key = null): CallAnswer;
}
