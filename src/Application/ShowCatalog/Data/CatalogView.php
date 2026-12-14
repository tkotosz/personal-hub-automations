<?php

declare(strict_types=1);

namespace App\Application\ShowCatalog\Data;

use App\Domain\Tool;

/** The tools rules can call and the event types (patterns, as the services' labels list them) they can use. */
final readonly class CatalogView
{
    /**
     * @param list<Tool> $tools
     * @param list<string> $events
     */
    public function __construct(public array $tools, public array $events)
    {
    }
}
