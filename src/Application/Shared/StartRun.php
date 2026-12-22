<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\Chain;
use App\Domain\Ids;
use App\Domain\Rule;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\Scheduler;
use DateTimeImmutable;
use RuntimeException;

/**
 * A rule started: a new run, its first step due now. At most once per start key (the same event,
 * the same schedule slot). A run of a rule without a check counts from its start: when the rule
 * reached its limit (RuleLimit) it pauses itself instead and no run starts. A run of a rule with a
 * check counts once it passes the first one (RunSteps). The run keeps the trace it was started in.
 */
final readonly class StartRun
{
    public function __construct(
        private Scheduler $scheduler,
        private Lifetime $lifetime,
        private Runs $runs,
        private Ids $ids,
        private RuleLimit $limit,
        private Chain $chain,
    ) {
    }

    /**
     * @param array<string, mixed> $trigger the trigger's values (`trigger.…`)
     * @return ?Run the run, or null: started for this key already, or the rule paused itself
     * @throws RuntimeException a store is down
     */
    public function start(Rule $rule, ?string $startKey, array $trigger, DateTimeImmutable $now): ?Run
    {
        if ($startKey !== null && $this->scheduler->started($rule->id, $startKey) !== null) {
            return null;
        }
        if (Run::countsAtStart($rule) && $this->limit->reached($rule, $now)) {
            return null;
        }
        $run = Run::start($this->ids->next(), $rule, $startKey, $trigger, $now, $this->chain->current());

        $run->cursor = $this->scheduler->cursor();
        $run->lifetime = $this->lifetime->days;
        if (!$this->runs->start($run)) {
            return null;
        }
        $this->scheduler->remember($run);
        return $run;
    }
}
