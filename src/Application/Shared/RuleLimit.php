<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\Announcements;
use App\Domain\Duration;
use App\Domain\Notification;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\Runs;
use App\Domain\Scheduler;
use App\Domain\Urgency;
use DateTimeImmutable;
use RuntimeException;

/**
 * The limit that keeps a rule from running in a loop: a rule whose runs counted as often as its
 * own limit within the last hour (`maxRunsPerHour`, Run::MAX_STARTS_PER_HOUR unless the rule says
 * otherwise) pauses itself, and the owner is notified once. Checked when a run would count: at its
 * start when the rule has no check, otherwise when it passes the first.
 */
final readonly class RuleLimit
{
    public function __construct(
        private Scheduler $scheduler,
        private Rules $rules,
        private Runs $runs,
        private Announcements $announcements,
    ) {
    }

    /**
     * Whether the rule reached its limit; when it did, it is paused now (once) and the owner notified.
     *
     * @throws RuntimeException a store is down
     */
    public function reached(Rule $rule, DateTimeImmutable $now): bool
    {
        $hourAgo = Duration::seconds(3600)->before($now);
        $limit = $rule->document->maxRunsPerHour;
        if ($this->runs->countedSince($rule->id, $hourAgo) < $limit) {
            return false;
        }
        if ($rule->enabled) {
            $rule->pause(
                'Ran ' . $limit . ' times within an hour: paused, so it cannot run in a loop.',
                $now,
            );
            $this->rules->save($rule);
            $this->scheduler->forget($rule->id);
            $this->announcements->notify(new Notification(
                $rule->id,
                "rule-paused:{$rule->id}:{$now->format('Y-m-d\TH:i')}",
                'Automation paused',
                "$rule->name ran $limit"
                . ' times within an hour, so it was turned off. Turn it on again once it is fixed.',
                "/automations?rule={$rule->id}",
                Urgency::Normal,
            ));
        }

        return true;
    }
}
