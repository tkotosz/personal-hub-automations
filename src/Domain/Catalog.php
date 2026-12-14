<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

/**
 * What rules can use, from the platform's collection of the services' tool files and labels: the
 * tool operations (the steps a rule can call) and the event types the services publish (what a
 * rule can start on or wait for). Read again when the platform collects them anew.
 */
interface Catalog
{
    /** @throws RuntimeException the catalog cannot be read */
    public function tool(string $name): ?Tool;

    /**
     * @return list<Tool> by name
     * @throws RuntimeException the catalog cannot be read
     */
    public function tools(): array;

    /**
     * The services' published event types, as their labels list them (`wornways.video.rendered`,
     * `activities.activity.*`).
     *
     * @return list<string>
     * @throws RuntimeException the catalog cannot be read
     */
    public function events(): array;
}
