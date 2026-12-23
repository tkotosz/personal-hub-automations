<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Application\ListDecisions\ReadModel\DecisionPage;
use App\Application\ListDecisions\ReadModel\ListedDecisions;
use App\Domain\Decision;
use App\Domain\Decisions;
use App\Domain\DecisionStatus;
use App\Infrastructure\DecisionRecords;
use DateTimeImmutable;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

use function Safe\json_decode;
use function Safe\json_encode;

/** The decisions in the service's database (`migrations/007-decisions.sql`). */
final readonly class SqlDecisions implements Decisions, ListedDecisions
{
    public function __construct(private PDO $pdo)
    {
    }

    public function get(string $id): ?Decision
    {
        return $this->select('SELECT state FROM decisions WHERE id = ?', [$id])[0] ?? null;
    }

    public function asked(string $source, string $key): ?Decision
    {
        return $this->select('SELECT state FROM decisions WHERE source = ? AND source_key = ?', [$source, $key])[0]
            ?? null;
    }

    public function save(Decision $decision): void
    {
        $this->run(
            'INSERT INTO decisions (id, source, source_key, status, asked_at, ended_at, state)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT (id) DO UPDATE'
            . ' SET status = excluded.status, ended_at = excluded.ended_at, state = excluded.state',
            [
                $decision->id,
                $decision->source,
                $decision->key,
                $decision->status->value,
                $decision->askedAt->getTimestamp(),
                $decision->endedAt?->getTimestamp(),
                json_encode(DecisionRecords::state($decision)),
            ],
        );
    }

    public function purge(DateTimeImmutable $before): int
    {
        return $this->run('DELETE FROM decisions WHERE ended_at < ?', [$before->getTimestamp()])->rowCount();
    }

    public function page(?DecisionStatus $status, ?string $source, int $first, int $offset): DecisionPage
    {
        $where = [];
        $parameters = [];
        if ($status !== null) {
            $where[] = 'status = ?';
            $parameters[] = $status->value;
        }
        if ($source !== null) {
            $where[] = 'source = ?';
            $parameters[] = $source;
        }
        $filter = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $found = $this->select(
            "SELECT state FROM decisions$filter ORDER BY asked_at DESC, id DESC LIMIT " . ($first + 1)
            . " OFFSET $offset",
            $parameters,
        );
        $count = (int) $this->run("SELECT COUNT(*) FROM decisions$filter", $parameters)->fetchColumn();

        return new DecisionPage(array_slice($found, 0, $first), count($found) > $first, $count);
    }

    /**
     * @param list<scalar|null> $parameters
     * @return list<Decision>
     */
    private function select(string $sql, array $parameters): array
    {
        $decisions = [];
        foreach ($this->run($sql, $parameters)->fetchAll(PDO::FETCH_COLUMN) as $state) {
            $decisions[] = DecisionRecords::decision(json_decode(is_string($state) ? $state : 'null', true));
        }

        return $decisions;
    }

    /** @param list<scalar|null> $parameters */
    private function run(string $sql, array $parameters): PDOStatement
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($parameters);

            return $statement;
        } catch (PDOException $exception) {
            throw new RuntimeException('The decisions: ' . $exception->getMessage(), 0, $exception);
        }
    }
}
