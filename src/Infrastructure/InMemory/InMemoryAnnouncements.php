<?php

declare(strict_types=1);

namespace App\Infrastructure\InMemory;

use App\Domain\Announcements;
use App\Domain\Decision;
use App\Domain\Notification;
use App\Domain\Run;
use App\Domain\Withdrawal;
use DateTimeImmutable;

/** What the app would announce, only listed: for the application tests. */
final class InMemoryAnnouncements implements Announcements
{
    /** @var list<Notification> */
    public array $notifications = [];

    /** @var list<Withdrawal> */
    public array $withdrawals = [];

    /** @var list<string> each run finished, `<run id> <status>` */
    public array $finished = [];

    public function __construct(private readonly InMemoryRules $rules)
    {
    }

    /** @var array<string,true> */
    private array $claims = [];

    public function notifyPer(string $ruleId, string $key, Notification $notification): bool
    {
        if (isset($this->claims["$ruleId:$key"]) || $this->rules->get($ruleId)?->enabled !== true) {
            return false;
        }
        $this->claims["$ruleId:$key"] = true;
        $this->notify($notification);
        return true;
    }

    public function notifyOnce(string $ruleId, Notification $notification, DateTimeImmutable $at): bool
    {
        $rule = $this->rules->get($ruleId);
        if ($rule === null || !$rule->enabled) {
            return false;
        }
        $rule->switch(false, $at);
        $this->rules->save($rule);
        $this->notify($notification);

        return true;
    }

    public function notify(Notification $notification): void
    {
        foreach ($this->notifications as $sent) {
            if ($sent->dedupeKey === $notification->dedupeKey) {
                return;
            }
        }
        $this->notifications[] = $notification;
    }

    public function withdraw(Withdrawal $withdrawal): void
    {
        foreach ($this->withdrawals as $sent) {
            if ($sent->dedupeKey === $withdrawal->dedupeKey) {
                return;
            }
        }
        $this->withdrawals[] = $withdrawal;
    }

    public function finished(Run $run): void
    {
        $this->finished[] = "$run->id {$run->status->value}";
    }
    /** @var list<string> each change of a decision, its status */
    public array $decisions = [];

    public function decision(Decision $decision): void
    {
        $this->decisions[] = $decision->status->value;
    }

    public function changed(string $id, int $revision, ?string $ruleId): void
    {
    }
}
