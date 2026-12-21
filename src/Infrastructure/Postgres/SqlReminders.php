<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Domain\Reminder;
use App\Domain\Reminders;
use PDO;

use function Safe\json_decode;
use function Safe\json_encode;

final readonly class SqlReminders implements Reminders
{
    public function __construct(private PDO $pdo)
    {
    }

    public function get(string $id): ?Reminder
    {
        $q = $this->pdo->prepare('SELECT state FROM reminders WHERE id=?');
        $q->execute([$id]);
        return self::read($q->fetchColumn());
    }

    public function owned(string $source, string $key): ?Reminder
    {
        $q = $this->pdo->prepare('SELECT state FROM reminders WHERE source=? AND source_key=?');
        $q->execute([$source, $key]);
        return self::read($q->fetchColumn());
    }

    private static function read(mixed $state): ?Reminder
    {
        return is_string($state) ? Reminder::restore(json_decode($state, true)) : null;
    }

    public function save(Reminder $reminder): void
    {
        $this->pdo->prepare('INSERT INTO reminders VALUES (?,?,?,?) ON CONFLICT(id) DO UPDATE SET state=excluded.state')
            ->execute([$reminder->id, $reminder->source, $reminder->key, json_encode($reminder->state())]);
    }

    public function claim(string $key): bool
    {
        $q = $this->pdo->prepare('INSERT INTO alerts VALUES (?) ON CONFLICT DO NOTHING');
        $q->execute([$key]);
        return $q->rowCount() === 1;
    }

    public function all(bool $missing = false): iterable
    {
        $q = $this->pdo->prepare('SELECT state FROM reminders' . ($missing
            ? ' WHERE NOT EXISTS (SELECT 1 FROM work WHERE work.id=reminders.id)' : '') . ' ORDER BY id');
        $q->execute();
        while (($row = self::read($q->fetchColumn())) !== null) {
            yield $row;
        }
    }
}
