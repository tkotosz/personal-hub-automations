<?php

declare(strict_types=1);

namespace App\Application\ManageReminder\Component;

use App\Application\ManageReminder\Data\Request;
use App\Application\ManageReminder\Data\Result;
use App\Application\Shared\ReminderManager;
use App\Domain\Calendar;
use App\Domain\InvalidRule;
use App\Domain\Reminders;
use App\Domain\RuleProblem;
use App\Domain\Scheduler;
use Psr\Clock\ClockInterface;
use Safe\DateTimeImmutable;

final readonly class Manage
{
    public function __construct(
        private ReminderManager $manager,
        private Reminders $store,
        private Scheduler $scheduler,
        private ClockInterface $clock
    ) {
    }

    public function __invoke(Request $request): Result|InvalidRule
    {
        if ($request->action === 'agenda') {
            return $this->agenda($request->fields);
        }
        return $this->scheduler->atomic(fn () => $this->change($request));
    }

    private function change(Request $request): Result|InvalidRule
    {
        $a = $request->fields;
        $id = is_string($a['id'] ?? null) ? $a['id'] : null;
        $occurrence = is_string($a['occurrence'] ?? null) ? $a['occurrence'] : null;
        $version = is_int($a['sourceRevision'] ?? null) ? $a['sourceRevision'] : null;
        $key = is_string($a['key'] ?? null) ? $a['key'] : null;
        /** @var array<string,mixed> $definition */
        $definition = is_array($a['definition'] ?? null) ? $a['definition'] : [];
        $r = match ($request->action) {
            'get' => $this->store->get($id ?? ''),
            'save' => $this->manager->save($definition, $id, $occurrence, $request->source, $key, $version,
                ($a['newOccurrence'] ?? false) === true),
            'withdraw' => $this->manager->cancelSource($request->source, $key ?? '', $version ?? 0),
            default => $this->manager->act(
                $id ?? '',
                $occurrence ?? '',
                $request->action,
                is_string($a['until'] ?? null) ? $a['until'] : null,
                ($a['fromNotification'] ?? false) === true
            ),
        };
        return $r instanceof InvalidRule ? $r : new Result($r === null ? [] : [$r->view()]);
    }

    /** @param array<string,mixed> $a */
    private function agenda(array $a): Result|InvalidRule
    {
        $from = $a['from'] ?? null;
        $to = $a['to'] ?? null;
        if (
            !is_string($from) || !is_string($to) || !Calendar::date($from) || !Calendar::date($to)
            || $from > $to || new DateTimeImmutable($from) < (new DateTimeImmutable($to))->modify('-366 days')
        ) {
            return new InvalidRule([new RuleProblem(['from'], 'Choose a date range of at most 366 days.')]);
        }
        $items = [];
        $now = $this->clock->now();
        foreach ($this->store->all() as $r) {
            if ($r->status === 'CANCELLED') {
                continue;
            }
            foreach ($r->completed as $day) {
                if ($day >= $from && $day <= $to) {
                    $items[] = $r->view($day);
                }
            }
            if ($r->status === 'DONE') {
                continue;
            }
            $day = $r->day;
            if ($day < $from && $r->spec->due($day) < $now) {
                $items[] = $r->view();
            }
            if ($day < $from) {
                $day = $r->spec->following((new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d'));
            }
            while ($day !== null && $day <= $to) {
                $items[] = $r->view($day);
                $day = $r->spec->following($day);
            }
        }
        usort($items, static fn (array $a, array $b): int =>  [$a['dueAt'], $a['id']] <=> [$b['dueAt'], $b['id']]);
        return new Result($items);
    }
}
