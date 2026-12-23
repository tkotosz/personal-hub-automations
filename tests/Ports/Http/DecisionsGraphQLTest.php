<?php

declare(strict_types=1);

namespace App\Tests\Ports\Http;

use App\Application\AnswerDecision\AnswerDecision;
use App\Application\AnswerDecision\Data\Answer;
use App\Application\AskQuestion\AskQuestion;
use App\Application\AskQuestion\Data\AgentQuestion;
use App\Application\FindDecision\Data\DecisionQuery;
use App\Application\FindDecision\FindDecision;
use App\Application\ListDecisions\Data\DecisionsQuery;
use App\Application\ListDecisions\ListDecisions;
use App\Application\ListDecisions\ReadModel\DecisionPage;
use App\Application\WithdrawDecision\Data\DecisionToWithdraw;
use App\Application\WithdrawDecision\WithdrawDecision;
use App\Domain\Choice;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use App\Domain\DecisionStatus;
use App\Domain\InvalidRule;
use App\Domain\RuleProblem;
use App\Domain\Urgency;
use App\Presentation\Http\GraphQL\AdminGraphQLEndpoint;
use App\Tests\TestContainer;
use LogicException;
use PersonalHub\Sdk\Actor\Actor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;
use Tkotosz\Container\Container;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipelines;
use Turnout\Testing\Requests;
use Turnout\Testing\Responses;
use Turnout\Testing\StandIn;

/** A port test: the decisions' fields, and who the request's client is taken for. */
final class DecisionsGraphQLTest extends TestCase
{
    private const string ANSWER = 'mutation($i: AnswerAutomationDecisionInput!) { answerAutomationDecision(input: $i)'
        . ' { decision { id status choice comment runId } userErrors { path code message } } }';

    public function testAnAgentAsksInItsOwnName(): void
    {
        $ask = StandIn::giving(self::decision());
        $question = ['question' => 'Do it?', 'choices' => [['label' => 'Yes']], 'expiresIn' => null];

        $answer = self::send('claude', 'mutation($i: AskAutomationDecisionInput!) { askAutomationDecision(input: $i)'
            . ' { decision { id question askedBy ruleId status choices { index label actions { kind tool destructive'
            . ' details conditions } } askedAt expiresAt } userErrors { code } } }', ['i' => $question], [
                AskQuestion::class => $ask,
            ]);

        unset($question['expiresIn']);
        self::assertEquals(new AgentQuestion($question, 'claude'), $ask->received());
        self::assertSame(['decision' => [
            'id' => 'd1',
            'question' => 'Do it?',
            'askedBy' => 'claude',
            'ruleId' => null,
            'status' => 'OPEN',
            'choices' => [
                ['index' => 0, 'label' => 'Yes', 'actions' => [[
                    'kind' => 'call',
                    'tool' => 'mail_trash',
                    'destructive' => true,
                    'details' => ['id' => 'm1'],
                    'conditions' => null,
                ]]],
                ['index' => 1, 'label' => 'No', 'actions' => []],
            ],
            'askedAt' => '2026-12-20T10:00:00.000Z',
            'expiresAt' => null,
        ], 'userErrors' => []], $answer['askAutomationDecision']);
    }

    public function testARefusedQuestionSaysWhere(): void
    {
        $answer = self::send(
            'claude',
            'mutation { askAutomationDecision(input: { question: "x", choices: [] }) { userErrors { path code } } }',
            [],
            [AskQuestion::class => StandIn::giving(new InvalidRule([new RuleProblem(['choices'], 'None.')]))],
        );

        self::assertSame(
            [['path' => ['input', 'choices'], 'code' => 'INVALID_QUESTION']],
            $answer['askAutomationDecision']['userErrors'] ?? null,
        );
    }

    #[DataProvider('clients')]
    public function testOnlyTheAdminAppIsTheOwner(?string $client, bool $owner): void
    {
        $take = StandIn::giving(new DecisionRefused('NOT_OPEN', 'Settled.'));

        $answer = self::send($client, self::ANSWER, ['i' => ['id' => 'd1', 'choice' => 1, 'comment' => 'Later']], [
            AnswerDecision::class => $take,
        ]);

        self::assertEquals(new Answer('d1', 1, 'Later', $owner), $take->received());
        self::assertSame(['decision' => null, 'userErrors' => [
            ['path' => ['id'], 'code' => 'NOT_OPEN', 'message' => 'Settled.'],
        ]], $answer['answerAutomationDecision']);
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function clients(): iterable
    {
        yield 'the admin app' => ['admin-app', true];
        yield 'an agent' => ['claude', false];
        yield 'the automations' => ['automations', false];
        yield 'nobody named' => [null, false];
    }

    public function testAButtonsKeyIsPassedOnEvenWhenEmpty(): void
    {
        $take = StandIn::giving(self::decision());

        self::send('admin-app', self::ANSWER, ['i' => ['id' => 'd1', 'choice' => 0, 'buttonKey' => '']], [
            AnswerDecision::class => $take,
        ]);

        self::assertEquals(new Answer('d1', 0, null, true, true, ''), $take->received());
    }

    public function testAnAgentReadsAndWithdrawsOnlyItsOwn(): void
    {
        $list = StandIn::giving(new DecisionPage([self::decision()], false, 1));
        $find = StandIn::giving(DecisionRefused::notFound());
        $withdraw = StandIn::giving(DecisionRefused::notFound());
        $standIns = [ListDecisions::class => $list, FindDecision::class => $find, WithdrawDecision::class => $withdraw];

        $read = self::send('gemini', '{ automationDecisions(status: OPEN, first: 5) { nodes { id } totalCount }'
            . ' automationDecision(id: "d1") { id } }', [], $standIns);
        self::send(
            'gemini',
            'mutation { withdrawAutomationDecision(id: "d1") { userErrors { code } } }',
            [],
            $standIns,
        );

        self::assertEquals(new DecisionsQuery(DecisionStatus::Open, 'gemini', 5, 0), $list->received());
        self::assertEquals(new DecisionQuery('d1', 'gemini'), $find->received());
        self::assertEquals(new DecisionToWithdraw('d1', 'gemini'), $withdraw->received());
        self::assertSame(['nodes' => [['id' => 'd1']], 'totalCount' => 1], $read['automationDecisions']);
        self::assertNull($read['automationDecision']);
    }

    public function testTheOwnerReadsEveryones(): void
    {
        $list = StandIn::giving(new DecisionPage([], false, 0));

        self::send('admin-app', '{ automationDecisions { totalCount } }', [], [ListDecisions::class => $list]);

        self::assertEquals(new DecisionsQuery(null, null, 20, 0), $list->received());
    }

    private static function decision(): Decision
    {
        return new Decision(
            'd1',
            'agent:claude',
            'k',
            'claude',
            'Do it?',
            null,
            null,
            Urgency::Normal,
            [
                new Choice('Yes', [
                    ['call' => 'mail_trash', 'inputs' => ['id' => 'm1'], 'allowDestructive' => true],
                ]),
                new Choice('No', []),
            ],
            ['manual' => []],
            [],
            [],
            'secret',
            null,
            new DateTimeImmutable('2026-12-20T10:00:00Z'),
            null,
        );
    }

    /**
     * @param array<string, mixed> $variables
     * @param array<class-string, StandIn> $standIns
     * @return array<string, array<string, mixed>|null> the answer's data
     */
    private static function send(?string $client, string $query, array $variables, array $standIns): array
    {
        $container = TestContainer::create([
            Pipelines::class => static fn (Container $c): Pipelines => new Pipelines($c)->with($standIns),
        ]);
        $container->get(Actor::class)->startRequest($client);
        $endpoint = $container->get(Pipelines::class)->resolve(AdminGraphQLEndpoint::class);
        $answer = $endpoint(Requests::json('/graphql/admin', ['query' => $query, 'variables' => $variables]));
        if ($answer instanceof NotAccepted) {
            throw new LogicException('The endpoint did not take the request');
        }
        $body = Responses::json($answer);
        self::assertIsArray($body);
        self::assertArrayNotHasKey('errors', $body, print_r($body, true));
        /** @var array<string, array<string, mixed>|null> $data */
        $data = $body['data'];

        return $data;
    }
}
