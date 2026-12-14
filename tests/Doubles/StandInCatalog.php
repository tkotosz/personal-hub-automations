<?php

declare(strict_types=1);

namespace App\Tests\Doubles;

use App\Domain\Catalog;
use App\Domain\Tool;
use App\Domain\ToolInput;

/** A catalog the tests fill: tools by name, published event types. */
final class StandInCatalog implements Catalog
{
    /** @var array<string, Tool> */
    private array $tools = [];

    /** @var list<string> */
    public array $events = [];

    /**
     * A tool: `<service>_<what>`, its inputs as `name: Type` (`!` required), reading, writing or destructive.
     *
     * @param list<string> $inputs
     */
    public function offer(string $name, array $inputs = [], string $kind = 'reads'): void
    {
        $this->tools[$name] = new Tool(
            $name,
            explode('_', $name)[0],
            "The $name tool",
            "query X { x }",
            'X',
            array_map(static function (string $input): ToolInput {
                [$field, $type] = array_map(trim(...), explode(':', $input, 2)) + [1 => 'String'];

                return new ToolInput($field, $type, str_ends_with($type, '!'));
            }, $inputs),
            $kind !== 'reads',
            $kind === 'destructive',
        );
    }

    public function withdraw(string $name): void
    {
        unset($this->tools[$name]);
    }

    public function tool(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    public function tools(): array
    {
        return array_values($this->tools);
    }

    public function events(): array
    {
        return $this->events;
    }
}
