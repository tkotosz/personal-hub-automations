<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Domain\Choice;
use App\Domain\Decision;
use App\Domain\DecisionStatus;
use App\Domain\Urgency;
use DateTimeImmutable;
use RuntimeException;

/** A decision as plain data and back, times as ISO 8601 in UTC with milliseconds. */
final readonly class DecisionRecords
{
    /** @return array<string, mixed> */
    public static function state(Decision $decision): array
    {
        $time = static fn (?DateTimeImmutable $at): ?string => $at === null ? null : RunRecords::time($at);

        return [
            'id' => $decision->id,
            'source' => $decision->source,
            'key' => $decision->key,
            'askedBy' => $decision->askedBy,
            'question' => $decision->question,
            'text' => $decision->text,
            'link' => $decision->link,
            'urgency' => $decision->urgency->value,
            'choices' => array_map(
                static fn (Choice $choice): array => ['label' => $choice->label, 'steps' => $choice->steps],
                $decision->choices,
            ),
            'trigger' => $decision->trigger,
            'before' => $decision->before,
            'known' => $decision->known,
            'buttonKey' => $decision->buttonKey,
            'trace' => $decision->trace,
            'askedAt' => $time($decision->askedAt),
            'expiresAt' => $time($decision->expiresAt),
            'status' => $decision->status->value,
            'choice' => $decision->choice,
            'comment' => $decision->comment,
            'endedAt' => $time($decision->endedAt),
            'runId' => $decision->runId,
            'error' => $decision->error,
        ];
    }

    public static function decision(mixed $state): Decision
    {
        $state = self::map($state);
        $text = static fn (string $name): ?string => is_string($state[$name] ?? null) ? $state[$name] : null;
        $id = $text('id');
        $askedAt = RunRecords::optionalTime($state['askedAt'] ?? null);
        $status = DecisionStatus::tryFrom($text('status') ?? '');
        $choices = array_map(static function (mixed $choice): Choice {
            $choice = self::map($choice);

            return new Choice(
                is_string($choice['label'] ?? null) ? $choice['label'] : '',
                array_map(self::map(...), self::list($choice['steps'] ?? null)),
            );
        }, self::list($state['choices'] ?? null));
        if ($id === null || $id === '' || $askedAt === null || $status === null || $choices === []) {
            throw new RuntimeException('A stored decision is not a decision');
        }

        return new Decision(
            $id,
            $text('source') ?? '',
            $text('key') ?? '',
            $text('askedBy') ?? '',
            $text('question') ?? '',
            $text('text'),
            $text('link'),
            Urgency::tryFrom($text('urgency') ?? '') ?? Urgency::Normal,
            $choices,
            self::map($state['trigger'] ?? null),
            array_values(array_filter(self::list($state['before'] ?? null), is_string(...))),
            self::map($state['known'] ?? null),
            $text('buttonKey') ?? '',
            $text('trace'),
            $askedAt,
            RunRecords::optionalTime($state['expiresAt'] ?? null),
            $status,
            is_int($state['choice'] ?? null) ? $state['choice'] : null,
            $text('comment'),
            RunRecords::optionalTime($state['endedAt'] ?? null),
            $text('runId'),
            $text('error'),
        );
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        $map = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
