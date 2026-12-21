<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Application\ListRules\ReadModel\ListedRules;
use App\Application\ListRules\ReadModel\RulePage;
use App\Domain\Document;
use App\Domain\DocumentCheck;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\TriggerKind;
use App\Infrastructure\RunRecords;
use PDO;
use PDOException;
use RuntimeException;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;

/** The rules in the service's PostgreSQL database (`migrations/001-automations.sql`). */
final readonly class PostgresRules implements Rules, ListedRules
{
    private const string COLUMNS = "id, revision, name, document, enabled, paused_reason, notify_on_failure, "
        . "(SELECT warning FROM work WHERE work.id=rules.id::text) AS warning, "
        . "(SELECT due FROM work WHERE work.id=rules.id::text) AS due, "
        . "to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.MS\"Z\"') AS created_at, "
        . "to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.MS\"Z\"') AS updated_at";

    public function __construct(private PDO $pdo)
    {
    }

    public function add(Rule $rule): Rule
    {
        $created = $this->write(
            'INSERT INTO rules (revision, id, name, document, enabled, paused_reason, notify_on_failure, trigger_kind,'
            . ' created_at, updated_at)'
            . ' VALUES (:revision, :id, :name, CAST(:document AS json), :enabled, :paused,'
            . ' :notify, :kind, :created, :updated)'
            . " ON CONFLICT ((document->>'ruleKey')) DO NOTHING",
            $rule,
        );
        if ($created) {
            return $rule;
        }
        $key = $rule->document->raw['ruleKey'] ?? null;
        $matches = $this->select(
            'SELECT ' . self::COLUMNS . " FROM rules WHERE document->>'ruleKey' = ?",
            [is_string($key) ? $key : ''],
        );
        return $matches[0] ?? throw new RuntimeException('The matching rule was removed. Try again.');
    }

    public function save(Rule $rule): void
    {
        $this->write(
            'UPDATE rules SET revision=:revision, name = :name, document = CAST(:document AS json), enabled = :enabled,'
            . ' paused_reason = :paused, notify_on_failure = :notify, trigger_kind = :kind, updated_at = :updated'
            . ' WHERE id = :id AND created_at = :created',
            $rule,
        );
    }

    public function get(string $id): ?Rule
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            return null;
        }
        $rows = $this->select('SELECT ' . self::COLUMNS . ' FROM rules WHERE id = ?', [$id]);

        return $rows[0] ?? null;
    }

    public function delete(string $id): void
    {
        try {
            $this->pdo->prepare('DELETE FROM rules WHERE id = ?')->execute([$id]);
        } catch (PDOException $exception) {
            throw new RuntimeException('The rules could not be saved: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function enabled(TriggerKind $kind): array
    {
        return $this->select(
            'SELECT ' . self::COLUMNS . ' FROM rules WHERE enabled AND trigger_kind = ? ORDER BY created_at, id',
            [$kind->value],
        );
    }

    public function page(int $first, int $offset): RulePage
    {
        $rules = $this->select(
            'SELECT ' . self::COLUMNS . ' FROM rules ORDER BY lower(name), id'
            . ' LIMIT ' . ($first + 1) . ' OFFSET ' . $offset,
            [],
        );
        try {
            $total = $this->pdo->query('SELECT COUNT(*) FROM rules');
        } catch (PDOException $exception) {
            throw new RuntimeException('The rules could not be read: ' . $exception->getMessage(), 0, $exception);
        }

        return new RulePage(
            array_slice($rules, 0, $first),
            count($rules) > $first,
            $total === false ? 0 : (int) $total->fetchColumn(),
        );
    }

    private function write(string $sql, Rule $rule): bool
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute([
                'id' => $rule->id,
                'revision' => $rule->revision,
                'name' => $rule->name,
                'document' => json_encode((object) $rule->document->raw),
                'enabled' => $rule->enabled ? 't' : 'f',
                'paused' => $rule->pausedReason,
                'notify' => $rule->notifyOnFailure ? 't' : 'f',
                'kind' => $rule->document->trigger->kind->value,
                'created' => RunRecords::time($rule->createdAt),
                'updated' => RunRecords::time($rule->updatedAt),
            ]);
            return $statement->rowCount() === 1;
        } catch (PDOException $exception) {
            throw new RuntimeException('The rules could not be saved: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param list<string> $parameters
     * @return list<Rule>
     */
    private function select(string $sql, array $parameters): array
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($parameters);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            throw new RuntimeException('The rules could not be read: ' . $exception->getMessage(), 0, $exception);
        }

        return array_map(self::rule(...), array_values(array_filter($rows, is_array(...))));
    }

    /** @param array<array-key, mixed> $row */
    private static function rule(array $row): Rule
    {
        $document = DocumentCheck::read(json_decode(is_string($row['document'] ?? null) ? $row['document'] : '', true));
        $id = $row['id'] ?? null;
        if (!$document instanceof Document || !is_string($id) || $id === '' || !is_string($row['name'] ?? null)) {
            throw new RuntimeException('A stored rule is not a rule');
        }

        return new Rule(
            $id,
            $row['name'],
            $document,
            $row['enabled'] === true,
            is_string($row['paused_reason'] ?? null) ? $row['paused_reason'] : null,
            $row['notify_on_failure'] === true,
            RunRecords::optionalTime($row['created_at'] ?? null)
                ?? throw new RuntimeException('A stored rule has no time'),
            RunRecords::optionalTime($row['updated_at'] ?? null)
                ?? throw new RuntimeException('A stored rule has no time'),
            is_int($row['revision']) ? $row['revision'] : 1,
            is_int($row['due']) ? gmdate('Y-m-d\TH:i:s.v\Z', $row['due']) : null,
            is_string($row['warning']) ? $row['warning'] : null,
        );
    }
}
