<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\Announcements;
use App\Domain\Calendar;
use App\Domain\Ids;
use App\Domain\InvalidRule;
use App\Domain\Reminder;
use App\Domain\Reminders;
use App\Domain\ReminderSpec;
use App\Domain\RuleProblem;
use App\Domain\Run;
use App\Domain\Scheduler;
use App\Domain\Withdrawal;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final readonly class ReminderManager
{
    /** The optional fields of a definition that change when it alerts. */
    private const array TIMING = ['steps', 'repeat', 'sticky', 'until', 'closesItself'];

    public function __construct(
        private Reminders $store,
        private Scheduler $scheduler,
        private ClockInterface $clock,
        private OwnerTimeZone $zone,
        private Ids $ids,
        private Announcements $events,
    ) {
    }

    /** @param array<string,mixed> $fields
     * @return array<string,mixed>|InvalidRule
     */
    public function fromRule(Run $run, string $step, array $fields): array|InvalidRule
    {
        $key = $fields['key'] ?? $run->id . ':' . $step;
        if (!is_string($key) || trim($key) === '') {
            return self::problem('key', 'Missing reminder key.');
        }
        $result = $this->save($fields, source: 'rule:' . $run->ruleId, key: $key);
        return $result instanceof Reminder ? $result->view() : $result;
    }

    /** Source is supplied by the authenticated adapter, never by the definition.
     * @param array<string,mixed> $fields
     */
    public function save(
        array $fields,
        ?string $id = null,
        ?string $occurrence = null,
        string $source = 'owner',
        ?string $key = null,
        ?int $version = null,
        bool $new = false
    ): Reminder|InvalidRule {
        $key ??= $this->ids->next();
        $old = $id === null ? $this->store->owned($source, $key) : $this->store->get($id);
        if (trim($key) === '' || strlen($key) > 512 || ($version !== null && $version < 1)) {
            return self::problem('key', 'Use a key of 1–512 bytes and a positive source revision.');
        }
        if ($id !== null && ($old === null || $old->source !== $source || $old->occurrence() !== $occurrence)) {
            return self::problem('occurrence', 'Missing or stale occurrence.');
        }
        if ($old !== null && $version !== null && $version <= $old->sourceRevision) {
            return $version === $old->sourceRevision ? $old : self::problem('sourceRevision', 'Stale source update.');
        }
        if ($old !== null && $source === 'owner' && $id === null && $version === null) {
            return $old;
        }
        $spec = ReminderSpec::from($fields, $this->zone->zone);
        if ($spec instanceof InvalidRule) {
            return $spec;
        }
        $r = $old ?? new Reminder($this->ids->next(), $source, $key, $spec, $spec->date);
        if ($old !== null) {
            ++$r->revision;
            if (
                $new || ($spec->date !== $r->spec->date && ($r->completed === [] || $r->status === 'DONE'
                || $spec->date > max($r->completed)))
            ) {
                $r->day = $spec->date;
                $r->snooze = null;
            }
            if ($new) {
                $r->status = 'OPEN';
                $r->completed = [];
            }
        }
        $timingChanged = $old === null || $new || $r->spec->date !== $spec->date || $r->spec->time !== $spec->time
            || $r->spec->zone->getName() !== $spec->zone->getName() || $r->spec->type !== $spec->type
            || array_intersect_key($r->spec->raw, array_flip(self::TIMING))
                !== array_intersect_key($spec->raw, array_flip(self::TIMING));
        $r->spec = $spec;
        $r->sourceRevision = $version ?? $r->sourceRevision;
        if ($timingChanged) {
            $r->plan($this->clock->now(), false);
        }
        $this->put($r);
        return $r;
    }

    public function cancelSource(string $source, string $key, int $version): Reminder|InvalidRule
    {
        $r = $this->store->owned($source, $key);
        if ($r === null || $version < $r->sourceRevision) {
            return self::problem('sourceRevision', 'Missing reminder or stale update.');
        }
        if ($version === $r->sourceRevision) {
            return $r;
        }
        $r->sourceRevision = $version;
        $this->cancel($r);
        return $r;
    }

    private function cancel(Reminder $r): void
    {
        ++$r->revision;
        $r->status = 'CANCELLED';
        $r->next = $r->snooze = null;
        $this->withdraw($r->answered('Cancelled', null, false));
        $this->put($r);
    }

    private function withdraw(?Withdrawal $withdrawal): void
    {
        if ($withdrawal !== null) {
            $this->events->withdraw($withdrawal);
        }
    }

    public function act(
        string $id,
        string $occurrence,
        string $action,
        ?string $until,
        bool $fromNotification = false
    ): Reminder|InvalidRule {
        $r = $this->store->get($id);
        if ($r === null || $r->occurrence() !== $occurrence || $r->status !== 'OPEN') {
            return self::problem('occurrence', 'Missing, closed or stale occurrence.');
        }
        if ($action === 'cancel') {
            $this->cancel($r);
            return $r;
        }
        $now = $this->clock->now();
        if ($action === 'done') {
            $r->done($now);
        } else {
            $time = Calendar::instant($until);
            $following = $r->spec->following($r->day);
            if (
                $time === null || $time <= $now
                || ($following !== null && $time >= $r->spec->warnings($following)[0])
            ) {
                return self::problem('until', 'Choose a future instant before the next occurrence.');
            }
            $r->snooze = $time->getTimestamp();
            $r->plan($now, false);
        }
        ++$r->revision;
        $this->withdraw($r->answered($action === 'done' ? 'Done' : 'Snoozed', $now, $fromNotification));
        $this->put($r);
        return $r;
    }

    private static function problem(string $path, string $message): InvalidRule
    {
        return new InvalidRule([new RuleProblem([$path], $message)]);
    }

    private function put(Reminder $r): void
    {
        $this->store->save($r);
        $this->plan($r);
        $this->events->changed(
            $r->id,
            $r->revision,
            str_starts_with($r->source, 'rule:') ? substr($r->source, 5) : null
        );
    }

    private function plan(Reminder $r): void
    {
        $this->scheduler->plan(
            $r->id,
            'reminder',
            $r->next === null ? null : $this->clock->now()->setTimestamp($r->next)
        );
    }

    public function due(DateTimeImmutable $now): void
    {
        foreach ($this->store->all(true) as $lost) {
            $this->plan($lost);
        }
        foreach ($this->scheduler->due('reminder', $now) as $id => $at) {
            $r = $this->store->get($id);
            if ($r === null) {
                $this->scheduler->forget($id);
                continue;
            }
            if ($r->next !== $at->getTimestamp() || $r->status !== 'OPEN') {
                $this->plan($r);
                continue;
            }
            $notice = $r->fire($now);
            if ($notice !== null && $this->store->claim($notice->dedupeKey)) {
                $this->events->notify($notice);
            }
            $this->put($r);
        }
    }
}
