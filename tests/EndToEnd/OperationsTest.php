<?php

declare(strict_types=1);

namespace App\Tests\EndToEnd;

use App\Presentation\Http\GraphQL\AdminSubgraph;
use App\Tests\Doubles\StandInCatalog;
use App\Tests\Doubles\StandInServices;
use App\Tests\TestContainer;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Validator\DocumentValidator;
use PHPUnit\Framework\TestCase;

use function Safe\file_get_contents;

final class OperationsTest extends TestCase
{
    public function testEveryToolValidatesAfterRemovingTheGatewayDirective(): void
    {
        $schema = TestContainer::create()->get(AdminSubgraph::class)->subgraph()->schema();
        $schema->assertValid();
        $doc = Parser::parse(file_get_contents(dirname(__DIR__, 2) . '/mcp-tools/admin.graphql'));
        foreach ($doc->definitions as $op) {
            self::assertInstanceOf(OperationDefinitionNode::class, $op);
            self::assertNotNull($op->name);
            self::assertSame('mcpTool', $op->directives[0]->name->value);
            $op->directives = new NodeList([]);
        }
        self::assertSame([], array_map(
            static fn ($e): string => $e->getMessage(),
            DocumentValidator::validate($schema, $doc)
        ));
    }

    public function testPreviewAndOwnerCommands(): void
    {
        $container = TestContainer::create();
        $api = $container->get(AdminSubgraph::class)->subgraph();
        $container->get(StandInCatalog::class)->offer('example_find', ['n: Int!']);
        $doc = ['version' => 2, 'trigger' => ['schedule' => ['cron' => '0 8 * * 1-5']],
            'steps' => [['id' => 'found', 'call' => 'example_find', 'inputs' => ['n' => 2]],
                ['notify' => ['title' => '{{ steps.found.name }}', 'once' => true]]]];
        $result = $api->execute(
            'query($doc:JSON!,$samples:JSON){dryRunAutomationRule(document:$doc,results:$samples)'
            . ' { times decisions userErrors {message} } automationRuns { totalCount }}',
            ['doc' => $doc, 'samples' => ['found' => ['name' => 'Hello']]]
        );
        self::assertStringContainsString('2026-12-16T07:00:00.000Z', print_r($result, true));
        self::assertStringContainsString('Hello', print_r($result, true));
        self::assertStringContainsString('[totalCount] => 0', print_r($result, true));
        self::assertSame([], $container->get(StandInServices::class)->calls);
        $saved = $api->execute(
            'mutation($d:JSON!){createAutomationReminder(definition:$d,key:"dentist")'
            . ' { reminder { title } userErrors {message} }}',
            ['d' => ['title' => 'Dentist', 'date' => '2026-12-16', 'time' => '09:00']]
        );
        self::assertSame(['data' => ['createAutomationReminder' => ['reminder' => ['title' => 'Dentist'],
            'userErrors' => []]]], $saved);
        $agenda = $api->execute('{automationAgenda(from:"2026-12-15",to:"2026-12-20"){nodes{title date} totalCount}}');
        self::assertSame(['data' => ['automationAgenda' => ['nodes' => [['title' => 'Dentist', 'date' => '2026-12-16']],
            'totalCount' => 1]]], $agenda);
    }
}
