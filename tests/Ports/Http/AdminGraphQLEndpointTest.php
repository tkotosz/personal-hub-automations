<?php

declare(strict_types=1);

namespace App\Tests\Ports\Http;

use App\Application\ListRules\Data\RulesQuery;
use App\Application\ListRules\ListRules;
use App\Application\ListRules\ReadModel\RulePage;
use App\Application\ManageReminder\Data\Request;
use App\Application\ManageReminder\Data\Result;
use App\Application\ManageReminder\ManageReminder;
use App\Application\RunRule\Data\HandRun;
use App\Application\RunRule\RunRule;
use App\Application\SaveRule\Data\RuleInput;
use App\Application\SaveRule\SaveRule;
use App\Domain\Document;
use App\Domain\DocumentCheck;
use App\Domain\InvalidRule;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use App\Domain\RuleNotStarted;
use App\Domain\RuleProblem;
use App\Presentation\Http\GraphQL\AdminGraphQLEndpoint;
use App\Tests\TestContainer;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Safe\DateTimeImmutable;
use Tkotosz\Container\Container;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipelines;
use Turnout\Testing\Requests;
use Turnout\Testing\Responses;
use Turnout\Testing\StandIn;

/**
 * A port test: the GraphQL endpoint on requests, stand-ins in place of its use cases. It checks
 * the endpoint's own work: the arguments made into the use cases' commands, and each result and
 * error answered in GraphQL's shape (a refused document as one user error per problem, at its
 * place under `input`; a store that is down as a GraphQL error).
 */
final class AdminGraphQLEndpointTest extends TestCase
{
    private const string CREATE = 'mutation($n: String!, $d: JSON!) {'
        . ' createAutomationRule(input: {name: $n, document: $d}) '
        . '{ rule { id name enabled triggerKind triggerEvent document notifyOnFailure }'
        . ' userErrors { path code message } } }';

    public function testTheInputIsTheCommandAndTheRuleIsAnswered(): void
    {
        $save = StandIn::giving(self::rule());
        $document = ['trigger' => ['event' => 'activities.activity.imported'], 'steps' => [['delay' => '2d']]];

        $answer = self::send(self::query(self::CREATE, ['n' => 'Later', 'd' => $document]), [SaveRule::class => $save]);

        self::assertEquals(new RuleInput(null, 'Later', $document, null), $save->received());
        self::assertSame(['data' => ['createAutomationRule' => [
            'rule' => [
                'id' => '01a278b7-2c00-7530-9d55-089fd6d43fb4',
                'name' => 'Later',
                'enabled' => true,
                'triggerKind' => 'EVENT',
                'triggerEvent' => 'activities.activity.imported',
                'document' => $document + ['version' => 2],
                'notifyOnFailure' => true,
            ],
            'userErrors' => [],
        ]]], Responses::json($answer));
    }

    public function testEachProblemIsAUserErrorAtItsPlace(): void
    {
        $answer = self::send(self::query(self::CREATE, ['n' => '', 'd' => []]), [SaveRule::class => StandIn::giving(
            new InvalidRule([
                new RuleProblem(['name'], 'A name is 1 to 100 characters.'),
                new RuleProblem(['document', 'steps', '0', 'call'], 'No service offers the tool x.'),
            ]),
        )]);

        self::assertSame(['data' => ['createAutomationRule' => ['rule' => null, 'userErrors' => [
            ['path' => ['input', 'name'], 'code' => 'INVALID_RULE', 'message' => 'A name is 1 to 100 characters.'],
            [
                'path' => ['input', 'document', 'steps', '0', 'call'],
                'code' => 'INVALID_RULE',
                'message' => 'No service offers the tool x.',
            ],
        ]]]], Responses::json($answer));
    }

    public function testARunByHandAnswersItsProblems(): void
    {
        $query = 'mutation($i: JSON) { runAutomationRule(input: {id: "r1", inputs: $i})'
            . ' { run { id } userErrors { path code message } } }';
        $run = StandIn::giving(new RuleNotFound('r1'));

        $notFound = self::send(self::query($query, ['i' => ['activityId' => 'a1']]), [RunRule::class => $run]);
        $paused = self::send(self::query($query), [RunRule::class => StandIn::giving(new RuleNotStarted('Paused.'))]);
        $list = self::send(
            self::query($query, ['i' => [1, 2]]),
            [RunRule::class => StandIn::giving(new RuleNotFound('r1'))],
        );

        self::assertEquals(new HandRun('r1', ['activityId' => 'a1']), $run->received());
        self::assertSame(
            [['path' => ['id'], 'code' => 'NOT_FOUND', 'message' => 'No such rule.']],
            self::errors($notFound, 'runAutomationRule'),
        );
        self::assertSame(
            [['path' => ['input', 'id'], 'code' => 'PAUSED', 'message' => 'Paused.']],
            self::errors($paused, 'runAutomationRule'),
        );
        $first = self::errors($list, 'runAutomationRule')[0] ?? null;
        self::assertSame('INVALID_INPUTS', is_array($first) ? $first['code'] ?? null : null);
    }

    public function testAnswersFromTheNotificationPassTheFlagOn(): void
    {
        $done = StandIn::giving(new Result([['id' => 'r1']]));
        $snooze = StandIn::giving(new Result([['id' => 'r1']]));
        $plain = StandIn::giving(new Result([['id' => 'r1']]));

        $answer = self::send(self::query(
            'mutation { doneAutomationReminder(id: "r1", occurrence: "2027-03-15@2", fromNotification: true)'
            . ' { reminder { id } userErrors { message } } }',
        ), [ManageReminder::class => $done]);
        self::send(self::query(
            'mutation { snoozeAutomationReminder(id: "r1", occurrence: "2027-03-15@2",'
            . ' until: "2027-03-16T09:00:00Z", fromNotification: true) { reminder { id } } }',
        ), [ManageReminder::class => $snooze]);
        self::send(self::query(
            'mutation { doneAutomationReminder(id: "r1", occurrence: "2027-03-15@2") { reminder { id } } }',
        ), [ManageReminder::class => $plain]);

        self::assertEquals(new Request('done', [
            'id' => 'r1', 'occurrence' => '2027-03-15@2', 'fromNotification' => true,
        ]), $done->received());
        self::assertEquals(new Request('snooze', [
            'id' => 'r1', 'occurrence' => '2027-03-15@2', 'until' => '2027-03-16T09:00:00Z',
            'fromNotification' => true,
        ]), $snooze->received());
        self::assertEquals(new Request('done', ['id' => 'r1', 'occurrence' => '2027-03-15@2']), $plain->received());
        self::assertSame(
            ['data' => ['doneAutomationReminder' => ['reminder' => ['id' => 'r1'], 'userErrors' => []]]],
            Responses::json($answer),
        );
    }

    public function testListsPageByOffset(): void
    {
        $list = StandIn::giving(new RulePage([self::rule()], true, 7));

        $answer = self::send(self::query(
            '{ automationRules(first: 1, after: "' . base64_encode('offset:3') . '")'
            . ' { nodes { name } pageInfo { hasNextPage endCursor } totalCount } }',
        ), [ListRules::class => $list]);

        self::assertEquals(new RulesQuery(1, 3), $list->received());
        self::assertSame(['data' => ['automationRules' => [
            'nodes' => [['name' => 'Later']],
            'pageInfo' => ['hasNextPage' => true, 'endCursor' => base64_encode('offset:4')],
            'totalCount' => 7,
        ]]], Responses::json($answer));
    }

    public function testAStoreThatIsDownIsAGraphQLError(): void
    {
        $answer = self::send(
            self::query('{ automationRules { totalCount } }'),
            [ListRules::class => StandIn::giving(new BrokenPipe(new RuntimeException('down'), 'FindRulePage'))],
        );

        $json = Responses::json($answer);
        self::assertIsArray($json);
        self::assertArrayHasKey('errors', $json);
    }

    public function testTheSubgraphGivesItsSchemaToTheGateway(): void
    {
        $json = Responses::json(self::send(self::query('{ _service { sdl } }'), []));

        self::assertIsArray($json);
        self::assertIsArray($json['data'] ?? null);
        self::assertIsArray($json['data']['_service'] ?? null);
        self::assertIsString($json['data']['_service']['sdl'] ?? null);
        self::assertStringContainsString('type AutomationRule', $json['data']['_service']['sdl']);
    }

    /** @return list<mixed> */
    private static function errors(mixed $answer, string $field): array
    {
        $json = Responses::json($answer);
        $errors = is_array($json) && is_array($json['data'] ?? null) && is_array($json['data'][$field] ?? null)
            ? $json['data'][$field]['userErrors'] ?? null
            : null;

        return is_array($errors) ? array_values($errors) : [];
    }

    private static function rule(): Rule
    {
        $document = DocumentCheck::read([
            'trigger' => ['event' => 'activities.activity.imported'],
            'steps' => [['delay' => '2d']],
        ]);
        if (!$document instanceof Document) {
            throw new LogicException('no document');
        }
        $at = new DateTimeImmutable('2026-12-15T08:00:00Z');

        return new Rule('01a278b7-2c00-7530-9d55-089fd6d43fb4', 'Later', $document, true, null, true, $at, $at);
    }

    /** @param array<string, mixed> $variables */
    private static function query(string $query, array $variables = []): ServerRequestInterface
    {
        return Requests::json('/graphql/admin', ['query' => $query, 'variables' => $variables]);
    }

    /** @param array<class-string, StandIn> $standIns */
    private static function send(ServerRequestInterface $request, array $standIns): mixed
    {
        // the resolvers run the use cases through the container's Pipelines: the stand-ins go there
        $container = TestContainer::create([
            Pipelines::class => static fn (Container $c): Pipelines => new Pipelines($c)->with($standIns),
        ]);
        $endpoint = $container->get(Pipelines::class)->resolve(AdminGraphQLEndpoint::class);
        $answer = $endpoint($request);
        if ($answer instanceof NotAccepted) {
            throw new LogicException('The endpoint did not take the request');
        }

        return $answer;
    }
}
