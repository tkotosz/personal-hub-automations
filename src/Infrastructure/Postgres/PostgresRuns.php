<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Application\ListRuns\ReadModel\ListedRuns;
use App\Application\ListRuns\ReadModel\RunPage;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\RunStatus;
use App\Infrastructure\RunRecords;
use DateTimeImmutable;
use PDO;
use PDOException;
use RuntimeException;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;

/** The runs in the service's PostgreSQL database (`migrations/001-automations.sql`). */
final readonly class PostgresRuns implements Runs, ListedRuns
{
    private const string TIME = "'YYYY-MM-DD\"T\"HH24:MI:SS.MS\"Z\"'";
    private const string COLUMNS = 'id, rule_id, rule_name, start_key, trigger, status, steps, next_step, '
        . 'waiting_for, error, snapshot, cursor_id, dispatch, unsafe, lifetime, trace, '
        . "to_char(resume_at AT TIME ZONE 'UTC', " . self::TIME . ') AS resume_at, '
        . "to_char(started_at AT TIME ZONE 'UTC', " . self::TIME . ') AS started_at, '
        . "to_char(finished_at AT TIME ZONE 'UTC', " . self::TIME . ') AS finished_at, '
        . "to_char(counted_at AT TIME ZONE 'UTC', " . self::TIME . ') AS counted_at';
    private const string UNFINISHED = "status IN ('RUNNING', 'WAITING','UNCERTAIN')";

    public function __construct(private PDO $pdo)
    {
    }

    public function start(Run $run): bool
    {
        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO runs (id, rule_id, rule_name, start_key, trigger, status, steps, next_step, waiting_for,'
                . ' wait_types, resume_at, started_at, finished_at, error, counted_at,'
                . ' snapshot, cursor_id,dispatch,unsafe,lifetime,trace)'
                . ' VALUES (:id, :rule, :name,'
                . ' :key, CAST(:trigger AS json), :status, CAST(:steps AS json), :next, CAST(:waiting AS json),'
                . ' CAST(:types AS text[]), :resume, :started, :finished, :error,'
                . ' :counted,:snapshot,:cursor,:dispatch,:unsafe,:lifetime,:trace)'
                . ' ON CONFLICT (rule_id, start_key) WHERE start_key IS NOT NULL DO NOTHING',
            );
            $insert->execute([
                ...$this->values($run),
                'snapshot' => json_encode([$run->snapshot?->raw, $run->revision, $run->reportFailure]),
                'rule' => $run->ruleId,
                'name' => $run->ruleName,
                'key' => $run->startKey,
                'trigger' => json_encode((object) $run->trigger),
                'started' => RunRecords::time($run->startedAt),
                'trace' => $run->trace,
            ]);

            return $insert->rowCount() > 0;
        } catch (PDOException $exception) {
            throw new RuntimeException('The runs could not be saved: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function save(Run $run): void
    {
        try {
            $this->pdo->prepare(
                'UPDATE runs SET status = :status, steps = CAST(:steps AS json), next_step = :next,'
                . ' waiting_for = CAST(:waiting AS json), wait_types = CAST(:types AS text[]), resume_at = :resume,'
                . ' finished_at = :finished, error = :error, counted_at = :counted, cursor_id=:cursor,'
                . ' dispatch=:dispatch,unsafe=:unsafe,lifetime=:lifetime WHERE id = :id',
            )->execute($this->values($run));
        } catch (PDOException $exception) {
            throw new RuntimeException('The runs could not be saved: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function get(string $id): ?Run
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            return null;
        }

        return $this->select('SELECT ' . self::COLUMNS . ' FROM runs WHERE id = ?', [$id])[0] ?? null;
    }

    public function due(DateTimeImmutable $now, int $limit): array
    {
        return $this->select(
            'SELECT ' . self::COLUMNS . " FROM runs WHERE id IN (SELECT id::uuid FROM work"
            . " WHERE kind='run' AND due <= :epoch) AND (status = 'RUNNING' OR resume_at <= :now"
            . " OR started_at + lifetime * interval '24 hours' <= :clock)"
            . ' ORDER BY started_at, sequence_no LIMIT ' . max(1, $limit),
            ['epoch' => $now->getTimestamp(), 'now' => RunRecords::time($now), 'clock' => RunRecords::time($now)],
        );
    }

    public function waitingFor(string $type): array
    {
        return $this->select(
            'SELECT ' . self::COLUMNS . " FROM runs WHERE status = 'WAITING' AND :type = ANY(wait_types)"
            . ' ORDER BY started_at, id',
            ['type' => $type],
        );
    }

    public function countedSince(string $ruleId, DateTimeImmutable $since): int
    {
        try {
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM runs WHERE rule_id = ? AND counted_at >= ?');
            $count->execute([$ruleId, RunRecords::time($since)]);

            return (int) $count->fetchColumn();
        } catch (PDOException $exception) {
            throw new RuntimeException('The runs could not be read: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function unfinished(string $ruleId): array
    {
        return $this->select(
            'SELECT ' . self::COLUMNS . ' FROM runs WHERE rule_id = :rule AND ' . self::UNFINISHED
            . ' ORDER BY started_at, id',
            ['rule' => $ruleId],
        );
    }

    public function purge(DateTimeImmutable $before): int
    {
        try {
            $this->pdo->prepare('UPDATE receipts SET payload=NULL WHERE received < ? AND payload IS NOT NULL'
                . ' AND seq <= (SELECT COALESCE(min(cursor_id),9223372036854775807) FROM'
                . ' runs WHERE finished_at IS NULL)')
                ->execute([$before->getTimestamp()]);
            $delete = $this->pdo->prepare('DELETE FROM runs WHERE finished_at < ?');
            $delete->execute([RunRecords::time($before)]);

            return $delete->rowCount();
        } catch (PDOException $exception) {
            throw new RuntimeException('The runs could not be purged: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function page(?string $ruleId, ?RunStatus $status, int $first, int $offset): RunPage
    {
        $where = [];
        $parameters = [];
        if ($ruleId !== null) {
            $where[] = 'rule_id::text = :rule';
            $parameters['rule'] = $ruleId;
        }
        if ($status !== null) {
            $where[] = 'status = :status';
            $parameters['status'] = $status->value;
        }
        $filter = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $runs = $this->select(
            'SELECT ' . self::COLUMNS . ' FROM runs' . $filter . ' ORDER BY started_at DESC, id DESC'
            . ' LIMIT ' . ($first + 1) . ' OFFSET ' . $offset,
            $parameters,
        );
        try {
            $total = $this->pdo->prepare('SELECT COUNT(*) FROM runs' . $filter);
            $total->execute($parameters);
            $count = (int) $total->fetchColumn();
        } catch (PDOException $exception) {
            throw new RuntimeException('The runs could not be read: ' . $exception->getMessage(), 0, $exception);
        }

        return new RunPage(array_slice($runs, 0, $first), count($runs) > $first, $count);
    }

    /** @return array<string, mixed> what a save writes */
    private function values(Run $run): array
    {
        $waits = RunRecords::waits($run);

        return [
            'id' => $run->id,
            'cursor' => $run->cursor, 'dispatch' => $run->dispatch, 'unsafe' => $run->unsafe ? 't' : 'f',
            'lifetime' => $run->lifetime,
            'status' => $run->status->value,
            'steps' => json_encode(RunRecords::steps($run)),
            'next' => $run->next,
            'waiting' => json_encode($waits),
            'types' => '{' . implode(',', array_map(
                static fn (array $wait): string => '"' . addcslashes($wait['event'], '"\\') . '"',
                $waits,
            )) . '}',
            'resume' => $run->resumeAt === null ? null : RunRecords::time($run->resumeAt),
            'finished' => $run->finishedAt === null ? null : RunRecords::time($run->finishedAt),
            'error' => $run->error,
            'counted' => $run->countedAt === null ? null : RunRecords::time($run->countedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $parameters
     * @return list<Run>
     */
    private function select(string $sql, array $parameters): array
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($parameters);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            throw new RuntimeException('The runs could not be read: ' . $exception->getMessage(), 0, $exception);
        }
        $runs = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['trigger', 'steps', 'waiting_for', 'snapshot'] as $json) {
                $row[$json] = json_decode(is_string($row[$json] ?? null) ? $row[$json] : 'null', true);
            }
            $runs[] = RunRecords::run($row);
        }

        return $runs;
    }
}
