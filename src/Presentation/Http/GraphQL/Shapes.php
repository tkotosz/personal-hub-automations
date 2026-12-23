<?php

declare(strict_types=1);

namespace App\Presentation\Http\GraphQL;

use App\Application\ShowCatalog\Data\CatalogView;
use App\Domain\Choice;
use App\Domain\Decision;
use App\Domain\InvalidRule;
use App\Domain\Rule;
use App\Domain\RuleProblem;
use App\Domain\Run;
use App\Domain\StepRecord;
use App\Domain\Tool;
use App\Domain\ToolInput;
use App\Domain\WaitFor;
use DateTimeImmutable;
use DateTimeZone;

/** The schema's shapes of the domain's values: what the resolvers answer. */
final readonly class Shapes
{
    /** @return array<string, mixed> */
    public static function rule(Rule $rule): array
    {
        $trigger = $rule->document->trigger;

        return [
            'id' => $rule->id,
            'name' => $rule->name,
            'document' => $rule->document->raw,
            'revision' => $rule->revision,
            'nextStart' => $rule->nextStart,
            'scheduleWarning' => $rule->scheduleWarning,
            'triggerKind' => strtoupper($trigger->kind->value),
            'triggerEvent' => $trigger->event,
            'enabled' => $rule->enabled,
            'pausedReason' => $rule->pausedReason,
            'notifyOnFailure' => $rule->notifyOnFailure,
            'createdAt' => self::time($rule->createdAt),
            'updatedAt' => self::time($rule->updatedAt),
        ];
    }

    /** @return array<string, mixed> */
    public static function run(Run $run): array
    {
        return [
            'id' => $run->id,
            'ruleId' => $run->ruleId,
            'ruleName' => $run->ruleName,
            'trigger' => $run->trigger,
            'revision' => $run->revision,
            'snapshot' => $run->snapshot?->raw,
            'status' => $run->status->value,
            'steps' => array_map(static fn (StepRecord $step): array => [
                'stepId' => $step->id,
                'kind' => $step->kind,
                'status' => $step->status->value,
                'inputs' => $step->inputs,
                'result' => $step->result,
                'error' => $step->error,
                'attempts' => $step->attempts,
                'startedAt' => self::time($step->startedAt),
                'finishedAt' => $step->finishedAt === null ? null : self::time($step->finishedAt),
            ], $run->steps),
            'waitingFor' => array_map(
                static fn (WaitFor $wait): array => ['event' => $wait->event, 'match' => $wait->match],
                $run->waitingFor,
            ),
            'resumeAt' => $run->resumeAt === null ? null : self::time($run->resumeAt),
            'startedAt' => self::time($run->startedAt),
            'finishedAt' => $run->finishedAt === null ? null : self::time($run->finishedAt),
            'error' => $run->error,
        ];
    }

    /** @return array<string, mixed> */
    public static function decision(Decision $decision): array
    {
        return [
            'id' => $decision->id,
            'question' => $decision->question,
            'text' => $decision->text,
            'link' => $decision->link,
            'askedBy' => $decision->askedBy,
            'ruleId' => $decision->ruleId(),
            'status' => $decision->status->value,
            'choices' => array_map(static fn (int $index, Choice $choice): array => [
                'index' => $index,
                'label' => $choice->label,
                'actions' => $decision->actions($index),
            ], array_keys($decision->choices), $decision->choices),
            'choice' => $decision->choice,
            'comment' => $decision->comment,
            'runId' => $decision->runId,
            'error' => $decision->error,
            'askedAt' => self::time($decision->askedAt),
            'expiresAt' => $decision->expiresAt === null ? null : self::time($decision->expiresAt),
            'endedAt' => $decision->endedAt === null ? null : self::time($decision->endedAt),
        ];
    }

    /** @return array<string, mixed> */
    public static function catalog(CatalogView $catalog): array
    {
        return [
            'tools' => array_map(static fn (Tool $tool): array => [
                'name' => $tool->name,
                'service' => $tool->service,
                'description' => $tool->description,
                'inputs' => array_map(
                    static fn (ToolInput $input): array => [
                        'name' => $input->name,
                        'type' => $input->type,
                        'required' => $input->required,
                    ],
                    $tool->inputs,
                ),
                'writes' => $tool->writes,
                'retrySafe' => $tool->retrySafe(),
                'destructive' => $tool->destructive,
            ], $catalog->tools),
            'events' => $catalog->events,
        ];
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @return array<string, mixed>
     */
    public static function page(array $nodes, bool $hasNextPage, int $totalCount, int $offset): array
    {
        return [
            'nodes' => $nodes,
            'pageInfo' => [
                'hasNextPage' => $hasNextPage,
                'endCursor' => $nodes === [] ? null : Arguments::cursor($offset + count($nodes)),
            ],
            'totalCount' => $totalCount,
        ];
    }

    /**
     * @param list<string> $under where the problems' paths start (`input`)
     * @return list<array<string, mixed>>
     */
    public static function problems(InvalidRule $invalid, array $under, string $code): array
    {
        return array_map(
            static fn (RuleProblem $problem): array => self::error(
                [...$under, ...$problem->path],
                $code,
                $problem->message,
            ),
            $invalid->problems,
        );
    }

    /** @return array<string, mixed> */
    public static function notFound(): array
    {
        return self::error(['id'], 'NOT_FOUND', 'No such rule.');
    }

    /**
     * @param list<string> $path
     * @return array<string, mixed>
     */
    public static function error(array $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }

    private static function time(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
