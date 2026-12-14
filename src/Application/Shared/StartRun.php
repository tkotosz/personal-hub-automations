<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\Announcements;
use App\Domain\Duration;
use App\Domain\Ids;
use App\Domain\Notification;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\Urgency;
use DateTimeImmutable;
use RuntimeException;

/**
 * A rule started: a new run, its first step due now. At most once per start key (the same event,
 * the same schedule slot). A rule that started 20 times within the last hour pauses itself
 * instead (so a rule whose action causes its own trigger cannot loop) and the owner is notified;
 * the runs it started already go on.
 */
final readonly class StartRun
{
    public function __construct(
        private Rules $rules,
        private Runs $runs,
        private Ids $ids,
        private Announcements $announcements,
    ) {
    }

    /**
     * @param array<string, mixed> $trigger the trigger's values (`trigger.…`)
     * @return ?Run the run, or null: started for this key already, or the rule paused itself
     * @throws RuntimeException a store is down
     */
    public function start(Rule $rule, ?string $startKey, array $trigger, DateTimeImmutable $now): ?Run
    {
        $hourAgo = Duration::seconds(3600)->before($now);
        if ($this->runs->startedSince($rule->id, $hourAgo) >= Run::MAX_STARTS_PER_HOUR) {
            $this->pause($rule, $now);

            return null;
        }
        $run = Run::start($this->ids->next(), $rule, $startKey, $trigger, $now);

        return $this->runs->start($run) ? $run : null;
    }

    private function pause(Rule $rule, DateTimeImmutable $now): void
    {
        if (!$rule->enabled) {
            return;
        }
        $rule->pause(
            'Started ' . Run::MAX_STARTS_PER_HOUR . ' times within an hour: paused, so it cannot run in a loop.',
            $now,
        );
        $this->rules->save($rule);
        $this->announcements->notify(new Notification(
            $rule->id,
            "rule-paused:{$rule->id}:{$now->format('Y-m-d\TH:i')}",
            'Automation paused',
            "$rule->name started " . Run::MAX_STARTS_PER_HOUR
            . ' times within an hour, so it was turned off. Turn it on again once it is fixed.',
            "/automations?rule={$rule->id}",
            Urgency::Normal,
        ));
    }
}
