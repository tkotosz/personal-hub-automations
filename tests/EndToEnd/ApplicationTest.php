<?php

declare(strict_types=1);

namespace App\Tests\EndToEnd;

use App\Tests\Doubles\StandInCatalog;
use App\Tests\TestContainer;
use PHPUnit\Framework\TestCase;
use Turnout\Testing\Requests;
use Turnout\Testing\Responses;

/**
 * End to end, a few on purpose: the service booted as `public/index.php` boots it, its middleware
 * included, on the test container's stores; the contract's endpoints answered, and a rule written
 * and read back through GraphQL. The rules are the features', the answers the port tests'.
 */
final class ApplicationTest extends TestCase
{
    public function testTheContractsEndpointsAnswer(): void
    {
        $kernel = TestContainer::kernel();

        $health = $kernel->handle(Requests::get('/health'));
        $metrics = $kernel->handle(Requests::get('/metrics'));
        $tools = $kernel->handle(Requests::get('/mcp-tools/admin.graphql'));

        self::assertSame(['status' => 'ok', 'checks' => ['database' => 'ok']], Responses::json($health));
        self::assertStringContainsString("automations_outbox_pending 0\n", (string) $metrics->getBody());
        self::assertStringContainsString("automations_runs{status=\"FAILED\"} 0\n", (string) $metrics->getBody());
        self::assertSame('application/graphql; charset=utf-8', $tools->getHeaderLine('content-type'));
        self::assertStringContainsString('@mcpTool(name: "automations_create_rule"', (string) $tools->getBody());
        self::assertNotSame('', $health->getHeaderLine('x-correlation-id'), 'the middleware ran');
    }

    public function testARuleWrittenIsReadBackWithTheCatalog(): void
    {
        $kernel = TestContainer::kernel();
        $catalog = $kernel->container()->get(StandInCatalog::class);
        $catalog->events = ['activities.activity.*'];
        $catalog->offer('activities_get', ['id: ID!']);

        $created = $kernel->handle(Requests::json('/graphql/admin', [
            'query' => 'mutation($d: JSON!) { createAutomationRule(input: {name: "Read", document: $d})'
                . ' { userErrors { message } } }',
            'variables' => ['d' => [
                'trigger' => ['event' => 'activities.activity.imported'],
                'steps' => [['call' => 'activities_get', 'inputs' => ['id' => '{{ trigger.data.id }}']]],
            ]],
        ]));
        $list = $kernel->handle(Requests::json('/graphql/admin', [
            'query' => '{ automationRules { nodes { name enabled triggerEvent } }'
                . ' automationCatalog { events tools { name inputs { name type required } } } }',
        ]));

        self::assertSame(['data' => ['createAutomationRule' => ['userErrors' => []]]], Responses::json($created));
        self::assertSame(['data' => [
            'automationRules' => ['nodes' => [
                ['name' => 'Read', 'enabled' => true, 'triggerEvent' => 'activities.activity.imported'],
            ]],
            'automationCatalog' => [
                'events' => ['activities.activity.*'],
                'tools' => [
                    ['name' => 'activities_get', 'inputs' => [['name' => 'id', 'type' => 'ID!', 'required' => true]]],
                ],
            ],
        ]], Responses::json($list));
    }
}
