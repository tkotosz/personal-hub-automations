<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Domain\Document;
use App\Domain\DocumentCheck;
use App\Domain\Run;
use App\Domain\RunStatus;
use App\Domain\StepRecord;
use App\Domain\StepStatus;
use App\Domain\WaitFor;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * A run as plain data and back: its step records and waits as JSON-ready arrays, times as
 * ISO 8601 in UTC with milliseconds. Both stores keep runs this way.
 */
final readonly class RunRecords
{
    /** @return list<array<string, mixed>> */
    public static function steps(Run $run): array
    {
        return array_map(static fn (StepRecord $record): array => [
            'id' => $record->id,
            'kind' => $record->kind,
            'status' => $record->status->value,
            'inputs' => $record->inputs,
            'result' => $record->result,
            'error' => $record->error,
            'attempts' => $record->attempts,
            'startedAt' => self::time($record->startedAt),
            'finishedAt' => $record->finishedAt === null ? null : self::time($record->finishedAt),
        ], $run->steps);
    }

    /** @return list<array{event: string, match: array<string, mixed>}> */
    public static function waits(Run $run): array
    {
        return array_map(
            static fn (WaitFor $wait): array => ['event' => $wait->event, 'match' => $wait->match],
            $run->waitingFor,
        );
    }

    /**
     * A run from its stored parts.
     *
     * @param array<array-key, mixed> $row id, rule_id, rule_name, start_key, trigger, status, steps,
     *     next_step, waiting_for, resume_at, started_at, finished_at, error, counted_at (JSON decoded, times
     *     as text)
     */
    public static function run(array $row): Run
    {
        $id = $row['id'] ?? null;
        $status = RunStatus::tryFrom(is_string($row['status'] ?? null) ? $row['status'] : '');
        if (!is_string($id) || $id === '' || $status === null) {
            throw new RuntimeException('A stored run is not a run');
        }

        $snapshot = self::list($row['snapshot'] ?? null);
        $document = DocumentCheck::read($snapshot[0] ?? null);
        return new Run(
            $id,
            self::string($row['rule_id'] ?? null),
            self::string($row['rule_name'] ?? null),
            is_string($row['start_key'] ?? null) ? $row['start_key'] : null,
            self::map($row['trigger'] ?? null),
            $status,
            array_map(self::record(...), self::list($row['steps'] ?? null)),
            is_int($row['next_step'] ?? null) ? $row['next_step'] : (int) self::string($row['next_step'] ?? '0'),
            array_map(
                static fn (mixed $wait): WaitFor => new WaitFor(
                    self::string(is_array($wait) ? ($wait['event'] ?? null) : null),
                    self::map(is_array($wait) ? ($wait['match'] ?? null) : null),
                ),
                self::list($row['waiting_for'] ?? null),
            ),
            self::optionalTime($row['resume_at'] ?? null),
            self::optionalTime($row['started_at'] ?? null) ?? throw new RuntimeException('A stored run has no start'),
            self::optionalTime($row['finished_at'] ?? null),
            is_string($row['error'] ?? null) ? $row['error'] : null,
            self::optionalTime($row['counted_at'] ?? null),
            $document instanceof Document ? $document : null,
            is_int($snapshot[1] ?? null) ? $snapshot[1] : 1,
            ($snapshot[2] ?? true) === true,
            is_int($row['cursor_id']) ? $row['cursor_id'] : 0,
            is_string($row['dispatch']) ? $row['dispatch'] : null,
            $row['unsafe'] === true,
            is_int($row['lifetime']) ? $row['lifetime'] : Run::MAX_DAYS,
            is_string($row['trace'] ?? null) ? $row['trace'] : null,
        );
    }

    public static function time(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function optionalTime(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.v\Z', $value, new DateTimeZone('UTC'))
            ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.u\Z', $value, new DateTimeZone('UTC'));

        return $time === false ? null : $time;
    }

    private static function record(mixed $raw): StepRecord
    {
        $raw = is_array($raw) ? $raw : [];

        return new StepRecord(
            self::string($raw['id'] ?? null),
            self::string($raw['kind'] ?? null),
            StepStatus::tryFrom(self::string($raw['status'] ?? null)) ?? StepStatus::Failed,
            $raw['inputs'] ?? null,
            $raw['result'] ?? null,
            is_string($raw['error'] ?? null) ? $raw['error'] : null,
            is_int($raw['attempts'] ?? null) ? $raw['attempts'] : 0,
            self::optionalTime($raw['startedAt'] ?? null) ?? throw new RuntimeException('A stored step has no start'),
            self::optionalTime($raw['finishedAt'] ?? null),
        );
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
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
