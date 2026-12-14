<?php

declare(strict_types=1);

namespace App\Application\RunRule\Component;

use App\Application\RunRule\Data\HandRun;
use App\Application\Shared\StartRun;
use App\Domain\InvalidRule;
use App\Domain\RuleNotFound;
use App\Domain\RuleNotStarted;
use App\Domain\RuleProblem;
use App\Domain\Rules;
use App\Domain\Run;
use App\Domain\TriggerKind;
use Psr\Clock\ClockInterface;

/**
 * The rule started by hand: a manual rule needs every input its trigger lists. An event rule run
 * by hand takes the inputs as the event's `data` too, so it can be tried with made-up data. The
 * run's steps are taken up by the worker. The store can be down: that throws.
 */
final readonly class StartByHand
{
    public function __construct(private Rules $rules, private StartRun $start, private ClockInterface $clock)
    {
    }

    public function __invoke(HandRun $hand): Run|RuleNotFound|InvalidRule|RuleNotStarted
    {
        $rule = $this->rules->get($hand->id);
        if ($rule === null) {
            return new RuleNotFound($hand->id);
        }
        $trigger = $rule->document->trigger;
        $missing = array_values(array_diff($trigger->inputs, array_keys($hand->inputs)));
        if ($missing !== []) {
            return new InvalidRule(array_map(
                static fn (string $name): RuleProblem => new RuleProblem(
                    ['inputs', $name],
                    "The rule needs the input $name.",
                ),
                $missing,
            ));
        }
        $now = $this->clock->now();
        $values = ['kind' => 'manual', 'time' => $now->format(DATE_ATOM), 'inputs' => $hand->inputs];
        if ($trigger->kind === TriggerKind::Event) {
            $values += ['type' => $trigger->event, 'data' => $hand->inputs, 'subject' => $hand->inputs['id'] ?? null];
        }
        $run = $this->start->start($rule, null, $values, $now);

        return $run ?? new RuleNotStarted(
            'It started ' . Run::MAX_STARTS_PER_HOUR . ' times within the last hour, so it is paused.',
        );
    }
}
