<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Domain\Run;
use App\Domain\Scheduler;
use DateTimeImmutable;
use PDO;
use Throwable;

use function Safe\json_decode;
use function Safe\json_encode;

/** One owner's short state transitions serialize on the same row. Never hold it across HTTP. */
final readonly class SqlScheduler implements Scheduler
{
    public function __construct(private PDO $pdo)
    {
    }

    public function atomic(callable $change): mixed
    {
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $this->pdo->query("SELECT id FROM work WHERE id = 'worker' FOR UPDATE");
            }
            $result = $change();
            if ($own) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($own) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function plan(string $id, string $kind, ?DateTimeImmutable $due, ?string $warning = null): void
    {
        $this->pdo->prepare('INSERT INTO work(id,kind,due,warning) VALUES (?,?,?,?) ON CONFLICT(id) DO UPDATE'
            . ' SET due=excluded.due, warning=excluded.warning')
            ->execute([$id, $kind, $due?->getTimestamp(), $warning]);
    }

    public function forget(string $id): void
    {
        $this->pdo->prepare('DELETE FROM work WHERE id=?')->execute([$id]);
    }

    public function due(string $kind, DateTimeImmutable $now): array
    {
        $rows = $this->pdo->prepare('SELECT id,due FROM work WHERE kind=? AND due <= ? ORDER BY due,id LIMIT 100');
        $rows->execute([$kind, $now->getTimestamp()]);
        $due = [];
        foreach ($rows->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $time) {
            if (is_string($id) && is_numeric($time)) {
                $due[$id] = $now->setTimestamp((int)$time);
            }
        }
        return $due;
    }

    public function receive(array $event, DateTimeImmutable $now): ?int
    {
        $insert = $this->pdo->prepare('INSERT INTO receipts(source,event_id,kind,received,payload)'
            . ' VALUES(?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING seq');
        $insert->execute([$event['source'], $event['id'], $event['type'], $now->getTimestamp(), json_encode($event)]);
        $id = $insert->fetchColumn();
        return is_numeric($id) ? (int)$id : null;
    }

    public function cursor(): int
    {
        $value = $this->pdo->query('SELECT MAX(seq) FROM receipts');
        $value = $value === false ? null : $value->fetchColumn();
        return is_numeric($value) ? (int)$value : 0;
    }

    public function since(int $cursor, string $type): iterable
    {
        $rows = $this->pdo->prepare('SELECT seq,payload FROM receipts WHERE seq>? AND kind=?'
            . ' AND payload IS NOT NULL ORDER BY seq');
        $rows->execute([$cursor, $type]);
        foreach ($rows->fetchAll(PDO::FETCH_KEY_PAIR) as $seq => $payload) {
            if (is_string($payload)) {
                /** @var array<string,mixed> $event */
                $event = json_decode($payload, true);
                yield (int)$seq => $event;
            }
        }
    }

    public function started(string $rule, string $key): ?string
    {
        $select = $this->pdo->prepare('SELECT run_id FROM starts WHERE rule_id=? AND start_key=?');
        $select->execute([$rule, $key]);
        $id = $select->fetchColumn();
        return is_string($id) ? $id : null;
    }

    public function remember(Run $run): void
    {
        if ($run->startKey !== null) {
            $this->pdo->prepare('INSERT INTO starts VALUES (?,?,?)')
                ->execute([$run->ruleId, $run->startKey, $run->id]);
        }
    }
}
