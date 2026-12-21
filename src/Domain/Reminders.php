<?php

declare(strict_types=1);

namespace App\Domain;

interface Reminders
{
    public function get(string $id): ?Reminder;
    public function owned(string $source, string $key): ?Reminder;
    public function save(Reminder $reminder): void;
    public function claim(string $key): bool;
    /** @return iterable<Reminder> */
    public function all(bool $missing = false): iterable;
}
