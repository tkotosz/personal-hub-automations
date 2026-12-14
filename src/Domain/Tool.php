<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * One of the services' tool operations (personal-hub contract/mcp-tools.md), as the catalog has
 * it: its name (`wornways_render`), the service that serves it, what it does, the operation to
 * send to that service's admin subgraph, its inputs, and whether it is destructive (a `delete…`,
 * `revoke…` or `purge…` mutation, or marked `confirm: "always"`).
 */
final readonly class Tool
{
    /** @param list<ToolInput> $inputs */
    public function __construct(
        public string $name,
        public string $service,
        public string $description,
        public string $operation,
        public string $operationName,
        public array $inputs,
        public bool $writes,
        public bool $destructive,
    ) {
    }

    public function input(string $name): ?ToolInput
    {
        foreach ($this->inputs as $input) {
            if ($input->name === $name) {
                return $input;
            }
        }

        return null;
    }
}
