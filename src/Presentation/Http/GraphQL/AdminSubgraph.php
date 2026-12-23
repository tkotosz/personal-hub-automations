<?php

declare(strict_types=1);

namespace App\Presentation\Http\GraphQL;

use App\Application\AnswerDecision\AnswerDecision;
use App\Application\AnswerDecision\Data\Answer;
use App\Application\AskQuestion\AskQuestion;
use App\Application\AskQuestion\Data\AgentQuestion;
use App\Application\ControlRun\ControlRun;
use App\Application\ControlRun\Data\Decision as RunDecision;
use App\Application\DeleteRule\Data\RuleToDelete;
use App\Application\DeleteRule\DeleteRule;
use App\Application\FindDecision\Data\DecisionQuery;
use App\Application\FindDecision\FindDecision;
use App\Application\FindRule\Data\RuleQuery;
use App\Application\FindRule\FindRule;
use App\Application\FindRun\Data\RunQuery;
use App\Application\FindRun\FindRun;
use App\Application\ListDecisions\Data\DecisionsQuery;
use App\Application\ListDecisions\ListDecisions;
use App\Application\ListRules\Data\RulesQuery;
use App\Application\ListRules\ListRules;
use App\Application\ListRuns\Data\RunsQuery;
use App\Application\ListRuns\ListRuns;
use App\Application\ManageReminder\Data\Request;
use App\Application\ManageReminder\ManageReminder;
use App\Application\Preview\Data\Sample;
use App\Application\Preview\Preview;
use App\Application\RunRule\Data\HandRun;
use App\Application\RunRule\RunRule;
use App\Application\SaveRule\Data\RuleInput;
use App\Application\SaveRule\SaveRule;
use App\Application\ShowCatalog\Data\CatalogQuery;
use App\Application\ShowCatalog\ShowCatalog;
use App\Application\SwitchRule\Data\RuleSwitch;
use App\Application\SwitchRule\SwitchRule;
use App\Application\WithdrawDecision\Data\DecisionToWithdraw;
use App\Application\WithdrawDecision\WithdrawDecision;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use App\Domain\DecisionStatus;
use App\Domain\InvalidRule;
use App\Domain\Rule;
use App\Domain\RuleNotFound;
use App\Domain\RuleNotStarted;
use App\Domain\Run;
use App\Domain\RunNotFound;
use App\Domain\RunStatus;
use PersonalHub\Sdk\Actor\Actor;
use RuntimeException;
use Tkotosz\GraphQLFederation\Subgraph;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipelines;

use function Safe\file_get_contents;

/**
 * The admin GraphQL subgraph (`schema/admin.graphql`, a Federation v2 subgraph): each field that
 * needs one resolved by running a use case. Expected problems come back as `userErrors` (a refused
 * document gives one per problem, at its place under `input.document`); a store that is down (a
 * `BrokenPipe`) is a GraphQL error, as the conventions say. Lists page by offset.
 */
final class AdminSubgraph
{
    private ?Subgraph $subgraph = null;

    public function __construct(private readonly Pipelines $pipelines, private readonly Actor $actor)
    {
    }

    public function subgraph(): Subgraph
    {
        return $this->subgraph ??= new Subgraph(
            sdl: file_get_contents(dirname(__DIR__, 4) . '/schema/admin.graphql'),
            resolvers: [
                'Query.validateAutomationRule' => fn (mixed $r, array $a): array => $this->preview($a, false),
                'Query.dryRunAutomationRule' => fn (mixed $r, array $a): array => $this->preview($a, true),
                'Query.automationReminder' => fn (mixed $r, array $a): mixed => $this->reminder($a, 'get')['reminder'],
                'Query.automationAgenda' => fn (mixed $r, array $a): array => $this->reminder($a, 'agenda'),
                'Mutation.cancelAutomationRun' => fn (mixed $r, array $a): array => $this->control($a, 'CANCEL'),
                'Mutation.resolveAutomationRun' => fn (mixed $r, array $a): array =>
                    $this->control($a, Arguments::string($a, 'decision') ?? ''),
                'Mutation.createAutomationReminder' => fn (mixed $r, array $a): array => $this->reminder($a, 'save'),
                'Mutation.updateAutomationReminder' => fn (mixed $r, array $a): array => $this->reminder($a, 'save'),
                'Mutation.doneAutomationReminder' => fn (mixed $r, array $a): array => $this->reminder($a, 'done'),
                'Mutation.snoozeAutomationReminder' => fn (mixed $r, array $a): array => $this->reminder($a, 'snooze'),
                'Mutation.cancelAutomationReminder' => fn (mixed $r, array $a): array => $this->reminder($a, 'cancel'),
                'Mutation.upsertAutomationReminder' => fn (mixed $r, array $a): array => $this->reminder($a, 'save'),
                'Mutation.withdrawAutomationReminder' => fn (mixed $r, array $a): array =>
                    $this->reminder($a, 'withdraw'),
                'Query.automationDecisions' => fn (mixed $r, array $a): array => $this->decisions($a),
                'Query.automationDecision' => fn (mixed $r, array $a): ?array => $this->decision(Arguments::id($a)),
                'Mutation.askAutomationDecision' => fn (mixed $r, array $a): array => $this->decisionPayload(
                    $this->pipelines->run(AskQuestion::class, new AgentQuestion(
                        array_filter(Arguments::input($a), static fn (mixed $value): bool => $value !== null),
                        $this->agent() ?? Actor::OWNER,
                    )),
                ),
                'Mutation.answerAutomationDecision' => fn (mixed $r, array $a): array => $this->answer(
                    Arguments::input($a),
                ),
                'Mutation.withdrawAutomationDecision' => fn (mixed $r, array $a): array => $this->decisionPayload(
                    $this->pipelines->run(
                        WithdrawDecision::class,
                        new DecisionToWithdraw(Arguments::id($a), $this->agent()),
                    ),
                ),
                'Query.automationRules' => fn (mixed $r, array $a): array => $this->rules($a),
                'Query.automationRule' => fn (mixed $r, array $a): ?array => $this->rule(Arguments::id($a)),
                'Query.automationRuns' => fn (mixed $r, array $a): array => $this->runs(
                    Arguments::string($a, 'ruleId'),
                    $a,
                ),
                'Query.automationRun' => fn (mixed $r, array $a): ?array => $this->run(Arguments::id($a)),
                'Query.automationCatalog' => fn (): array => $this->catalog(),
                'AutomationRule.runs' => fn (mixed $rule, array $a): array => $this->runs(
                    is_array($rule) && is_string($rule['id'] ?? null) ? $rule['id'] : '',
                    $a,
                ),
                'AutomationRun.rule' => fn (mixed $run): ?array => $this->rule(
                    is_array($run) && is_string($run['ruleId'] ?? null) ? $run['ruleId'] : '',
                ),
                'Mutation.createAutomationRule' => fn (mixed $r, array $a): array => $this->save(
                    null,
                    Arguments::input($a),
                ),
                'Mutation.updateAutomationRule' => fn (mixed $r, array $a): array => $this->save(
                    Arguments::string(Arguments::input($a), 'id') ?? '',
                    Arguments::input($a),
                ),
                'Mutation.enableAutomationRule' => fn (mixed $r, array $a): array => $this->rulePayload(
                    $this->pipelines->run(SwitchRule::class, new RuleSwitch(Arguments::id($a), true)),
                ),
                'Mutation.disableAutomationRule' => fn (mixed $r, array $a): array => $this->rulePayload(
                    $this->pipelines->run(SwitchRule::class, new RuleSwitch(Arguments::id($a), false)),
                ),
                'Mutation.deleteAutomationRule' => fn (mixed $r, array $a): array => $this->rulePayload(
                    $this->pipelines->run(DeleteRule::class, new RuleToDelete(Arguments::id($a))),
                ),
                'Mutation.runAutomationRule' => fn (mixed $r, array $a): array => $this->runByHand(
                    Arguments::input($a),
                ),
            ],
            references: [
                'AutomationDecision' => fn (array $representation): ?array => $this->decision(
                    Arguments::id($representation),
                ),
                'AutomationRule' => fn (array $representation): ?array => $this->rule(Arguments::id($representation)),
                'AutomationRun' => fn (array $representation): ?array => $this->run(Arguments::id($representation)),
            ],
        );
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function rules(array $args): array
    {
        [$first, $offset] = Arguments::paging($args);
        $page = $this->pipelines->run(ListRules::class, new RulesQuery($first, $offset));
        if ($page instanceof BrokenPipe) {
            throw new RuntimeException('The rules could not be read', 0, $page->exception);
        }

        return Shapes::page(array_map(Shapes::rule(...), $page->rules), $page->hasNextPage, $page->totalCount, $offset);
    }

    /** @return array<string, mixed>|null */
    private function rule(string $id): ?array
    {
        $rule = $this->pipelines->run(FindRule::class, new RuleQuery($id));

        return match (true) {
            $rule instanceof Rule => Shapes::rule($rule),
            $rule instanceof RuleNotFound => null,
            $rule instanceof BrokenPipe
                => throw new RuntimeException('The rule could not be read', 0, $rule->exception),
        };
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function runs(?string $ruleId, array $args): array
    {
        [$first, $offset] = Arguments::paging($args);
        $status = RunStatus::tryFrom(Arguments::string($args, 'status') ?? '');
        $page = $this->pipelines->run(ListRuns::class, new RunsQuery($ruleId, $status, $first, $offset));
        if ($page instanceof BrokenPipe) {
            throw new RuntimeException('The runs could not be read', 0, $page->exception);
        }

        return Shapes::page(array_map(Shapes::run(...), $page->runs), $page->hasNextPage, $page->totalCount, $offset);
    }

    /** @return array<string, mixed>|null */
    private function run(string $id): ?array
    {
        $run = $this->pipelines->run(FindRun::class, new RunQuery($id));

        return match (true) {
            $run instanceof Run => Shapes::run($run),
            $run instanceof RunNotFound => null,
            $run instanceof BrokenPipe => throw new RuntimeException('The run could not be read', 0, $run->exception),
        };
    }

    /** @return array<string, mixed> */
    private function catalog(): array
    {
        $catalog = $this->pipelines->run(ShowCatalog::class, new CatalogQuery());
        if ($catalog instanceof BrokenPipe) {
            throw new RuntimeException('The catalog could not be read', 0, $catalog->exception);
        }

        return Shapes::catalog($catalog);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function save(?string $id, array $input): array
    {
        $notify = $input['notifyOnFailure'] ?? null;

        return $this->rulePayload($this->pipelines->run(SaveRule::class, new RuleInput(
            $id,
            Arguments::string($input, 'name') ?? '',
            $input['document'] ?? null,
            is_bool($notify) ? $notify : null,
        )));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function runByHand(array $input): array
    {
        $inputs = $input['inputs'] ?? [];
        if (!is_array($inputs) || ($inputs !== [] && array_is_list($inputs))) {
            return ['run' => null, 'userErrors' => [
                Shapes::error(['input', 'inputs'], 'INVALID_INPUTS', 'inputs is a map of names to values.'),
            ]];
        }
        $named = [];
        foreach ($inputs as $key => $value) {
            $named[(string) $key] = $value;
        }
        $run = $this->pipelines->run(
            RunRule::class,
            new HandRun(Arguments::string($input, 'id') ?? '', $named, Arguments::string($input, 'requestId'))
        );

        return match (true) {
            $run instanceof Run => ['run' => Shapes::run($run), 'userErrors' => []],
            $run instanceof RuleNotFound => ['run' => null, 'userErrors' => [Shapes::notFound()]],
            $run instanceof InvalidRule
                => ['run' => null, 'userErrors' => Shapes::problems($run, ['input'], 'MISSING_INPUT')],
            $run instanceof RuleNotStarted
                => ['run' => null, 'userErrors' => [Shapes::error(['input', 'id'], 'PAUSED', $run->reason)]],
            $run instanceof BrokenPipe => throw new RuntimeException('The rule could not be run', 0, $run->exception),
        };
    }

    /** @return array<string, mixed> */
    private function rulePayload(Rule|RuleNotFound|InvalidRule|BrokenPipe $rule): array
    {
        return match (true) {
            $rule instanceof Rule => ['rule' => Shapes::rule($rule), 'userErrors' => []],
            $rule instanceof RuleNotFound => ['rule' => null, 'userErrors' => [Shapes::notFound()]],
            $rule instanceof InvalidRule
                => ['rule' => null, 'userErrors' => Shapes::problems($rule, ['input'], 'INVALID_RULE')],
            $rule instanceof BrokenPipe
                => throw new RuntimeException('The rule could not be saved', 0, $rule->exception),
        };
    }

    /** The agent that asks (`x-hub-client`); null for the owner, and when the request names nobody. */
    private function agent(): ?string
    {
        $who = $this->actor->current();

        return $who === Actor::OWNER ? null : $who;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function decisions(array $args): array
    {
        [$first, $offset] = Arguments::paging($args);
        $status = DecisionStatus::tryFrom(Arguments::string($args, 'status') ?? '');
        $page = $this->pipelines->run(
            ListDecisions::class,
            new DecisionsQuery($status, $this->agent(), $first, $offset),
        );
        if ($page instanceof BrokenPipe) {
            throw new RuntimeException('The decisions could not be read', 0, $page->exception);
        }

        return Shapes::page(
            array_map(Shapes::decision(...), $page->decisions),
            $page->hasNextPage,
            $page->totalCount,
            $offset,
        );
    }

    /** @return array<string, mixed>|null */
    private function decision(string $id): ?array
    {
        $decision = $this->pipelines->run(FindDecision::class, new DecisionQuery($id, $this->agent()));

        return match (true) {
            $decision instanceof Decision => Shapes::decision($decision),
            $decision instanceof DecisionRefused => null,
            $decision instanceof BrokenPipe
                => throw new RuntimeException('The decision could not be read', 0, $decision->exception),
        };
    }

    /**
     * Only a request surely from the admin app is the owner's: one that names nobody is refused.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function answer(array $input): array
    {
        return $this->decisionPayload($this->pipelines->run(AnswerDecision::class, new Answer(
            Arguments::string($input, 'id') ?? '',
            is_int($input['choice'] ?? null) ? $input['choice'] : -1,
            Arguments::string($input, 'comment'),
            $this->actor->current() === Actor::OWNER,
            ($input['buttonKey'] ?? null) !== null,
            Arguments::string($input, 'buttonKey'),
        )));
    }

    /** @return array<string, mixed> */
    private function decisionPayload(Decision|DecisionRefused|InvalidRule|BrokenPipe $decision): array
    {
        return match (true) {
            $decision instanceof Decision => ['decision' => Shapes::decision($decision), 'userErrors' => []],
            $decision instanceof DecisionRefused => ['decision' => null, 'userErrors' => [
                Shapes::error(['id'], $decision->code, $decision->message),
            ]],
            $decision instanceof InvalidRule
                => ['decision' => null, 'userErrors' => Shapes::problems($decision, ['input'], 'INVALID_QUESTION')],
            $decision instanceof BrokenPipe
                => throw new RuntimeException('The decision could not be saved', 0, $decision->exception),
        };
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function preview(array $args, bool $dry): array
    {
        $result = $this->pipelines->run(Preview::class, new Sample($args['document'], $args, $dry));
        if ($result instanceof BrokenPipe) {
            throw new RuntimeException('Preview failed', 0, $result->exception);
        }
        if ($result instanceof InvalidRule) {
            return ['times' => [], 'decisions' => [],
                'userErrors' => Shapes::problems($result, ['document'], 'INVALID_RULE')];
        }
        return ['times' => $result->times, 'decisions' => $result->decisions, 'userErrors' => []];
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function control(array $args, string $action): array
    {
        $result = $this->pipelines->run(
            ControlRun::class,
            new RunDecision(Arguments::id($args), $action, $args['result'] ?? null)
        );
        if ($result instanceof BrokenPipe) {
            throw new RuntimeException('Run decision failed', 0, $result->exception);
        }
        return $result instanceof InvalidRule
            ? ['run' => null, 'userErrors' => Shapes::problems($result, [], 'INVALID_RUN_STATE')]
            : ['run' => Shapes::run($result), 'userErrors' => []];
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function reminder(array $args, string $action): array
    {
        $result = $this->pipelines->run(ManageReminder::class, new Request($action, $args));
        if ($result instanceof BrokenPipe) {
            throw new RuntimeException('Reminder operation failed', 0, $result->exception);
        }
        $items = $result instanceof InvalidRule ? [] : $result->items;
        $errors = $result instanceof InvalidRule ? Shapes::problems($result, [], 'INVALID_REMINDER') : [];
        if ($action === 'agenda') {
            [$first, $offset] = Arguments::paging($args);
            return Shapes::page(
                array_slice($items, $offset, $first),
                count($items) > $offset + $first,
                count($items),
                $offset
            )
                + ['userErrors' => $errors];
        }
        return ['reminder' => $items[0] ?? null, 'userErrors' => $errors];
    }
}
