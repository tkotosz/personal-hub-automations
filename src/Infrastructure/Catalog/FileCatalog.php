<?php

declare(strict_types=1);

namespace App\Infrastructure\Catalog;

use App\Domain\Catalog;
use App\Domain\Tool;
use App\Domain\ToolInput;
use GraphQL\Error\SyntaxError;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\NonNullTypeNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Language\AST\VariableDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Language\Printer;
use JsonException;
use RuntimeException;
use Safe\Exceptions\FilesystemException;

use function Safe\file_get_contents;
use function Safe\filemtime;
use function Safe\glob;
use function Safe\preg_match;

/**
 * The catalog as the platform collects it (personal-hub's bin/compose-schema writes it into
 * `var/catalog/`, mounted read-only): `services.json`, every running service with its admin
 * subgraph's address and the event types its label says it publishes, and `tools/<service>.graphql`,
 * each service's admin tool file (personal-hub contract/mcp-tools.md). Read again whenever a file
 * changed. `{ADMIN_URL}` in a description becomes nothing, so the links read as admin paths.
 */
final class FileCatalog implements Catalog
{
    private string $read = '';

    /** @var array<string, Tool> by name */
    private array $tools = [];

    /** @var array<string, string> each service's admin subgraph address */
    private array $addresses = [];

    /** @var list<string> */
    private array $events = [];

    public function __construct(private readonly string $directory)
    {
    }

    public function tool(string $name): ?Tool
    {
        $this->load();

        return $this->tools[$name] ?? null;
    }

    public function tools(): array
    {
        $this->load();

        return array_values($this->tools);
    }

    public function events(): array
    {
        $this->load();

        return $this->events;
    }

    /** The admin subgraph's address of a service (`http://wornways:8080/graphql/admin`). */
    public function address(string $service): ?string
    {
        $this->load();

        return $this->addresses[$service] ?? null;
    }

    private function load(): void
    {
        clearstatcache();
        $files = glob($this->directory . '/tools/*.graphql');
        sort($files);
        $services = $this->directory . '/services.json';
        $stamp = implode('|', array_map(self::stamp(...), [$services, ...$files]));
        if ($stamp === $this->read) {
            return;
        }
        $list = $this->services($services);
        $tools = [];
        foreach ($files as $file) {
            $service = basename($file, '.graphql');
            if ($service !== 'automations' && isset($list[$service])) {
                foreach ($this->toolsOf($service, $file) as $tool) {
                    $tools[$tool->name] = $tool;
                }
            }
        }
        ksort($tools);
        $events = [];
        foreach ($list as $service) {
            array_push($events, ...$service['publishes']);
        }
        $this->tools = $tools;
        $this->addresses = array_map(static fn (array $service): string => $service['admin'], $list);
        $this->events = array_values(array_unique($events));
        $this->read = $stamp;
    }

    /** @return array<string, array{admin: string, publishes: list<string>}> */
    private function services(string $file): array
    {
        $missing = "The catalog cannot be read: $file is missing (does personal-hub's bin/compose-schema write it?)";
        if (!is_file($file)) {
            throw new RuntimeException($missing);
        }
        try {
            $text = file_get_contents($file);
        } catch (FilesystemException $exception) {
            throw new RuntimeException($missing, 0, $exception);
        }
        try {
            $list = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("The catalog cannot be read: $file is no JSON", 0, $exception);
        }
        $services = [];
        foreach (is_array($list) ? $list : [] as $service) {
            if (!is_array($service) || !is_string($service['name'] ?? null) || !is_string($service['admin'] ?? null)) {
                continue;
            }
            $publishes = is_string($service['publishes'] ?? null) ? explode(',', $service['publishes']) : [];
            $services[$service['name']] = [
                'admin' => $service['admin'],
                'publishes' => array_values(array_filter(
                    array_map(trim(...), $publishes),
                    static fn (string $p): bool => $p !== '',
                )),
            ];
        }

        return $services;
    }

    /** @return list<Tool> a service's tools; a file that does not parse gives none */
    private function toolsOf(string $service, string $file): array
    {
        try {
            $document = Parser::parse(file_get_contents($file), ['noLocation' => true]);
        } catch (SyntaxError | FilesystemException) {
            return [];
        }
        $tools = [];
        foreach ($document->definitions as $definition) {
            if (!$definition instanceof OperationDefinitionNode || $definition->name === null) {
                continue;
            }
            $arguments = [];
            foreach ($definition->directives as $directive) {
                if ($directive->name->value !== 'mcpTool') {
                    continue;
                }
                foreach ($directive->arguments as $argument) {
                    if ($argument->value instanceof StringValueNode) {
                        $arguments[$argument->name->value] = $argument->value->value;
                    }
                }
            }
            if (!isset($arguments['name'])) {
                continue;
            }
            $tools[] = self::toolOf($service, $definition->name->value, $definition, $arguments);
        }

        return $tools;
    }

    /** A file's time of change, as part of the stamp that says whether to read the catalog again. */
    private static function stamp(string $file): string
    {
        try {
            return $file . ':' . (is_file($file) ? filemtime($file) : '-');
        } catch (FilesystemException) {
            return $file . ':-';
        }
    }

    /** @param array<string, string> $arguments the `@mcpTool` directive's */
    private static function toolOf(
        string $service,
        string $operationName,
        OperationDefinitionNode $definition,
        array $arguments,
    ): Tool {
        $operation = $definition->cloneDeep();
        $operation->directives = new NodeList([]);
        $writes = $definition->operation === 'mutation';
        $deletes = false;
        foreach ($definition->selectionSet->selections as $selection) {
            if (
                $selection instanceof FieldNode
                && preg_match('/^(delete|revoke|purge)/', $selection->name->value) === 1
            ) {
                $deletes = true;
            }
        }
        $inputs = [];
        foreach ($definition->variableDefinitions as $variable) {
            /** @var VariableDefinitionNode $variable */
            $inputs[] = new ToolInput(
                $variable->variable->name->value,
                Printer::doPrint($variable->type),
                $variable->type instanceof NonNullTypeNode && $variable->defaultValue === null,
            );
        }

        return new Tool(
            $arguments['name'],
            $service,
            str_replace('{ADMIN_URL}', '', $arguments['description'] ?? ''),
            Printer::doPrint($operation),
            $operationName,
            $inputs,
            $writes,
            $writes && ($deletes || ($arguments['confirm'] ?? '') === 'always'),
        );
    }
}
