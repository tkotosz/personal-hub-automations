<?php

declare(strict_types=1);

namespace App\Application\Preview\Component;

use App\Application\Preview\Data\Forecast;
use App\Application\Preview\Data\Sample;
use App\Application\Shared\OwnerTimeZone;
use App\Domain\ActionStep;
use App\Domain\Calendar;
use App\Domain\CallStep;
use App\Domain\Catalog;
use App\Domain\CheckStep;
use App\Domain\DelayStep;
use App\Domain\DocumentCheck;
use App\Domain\InvalidRule;
use App\Domain\RuleProblem;
use App\Domain\ToolInput;
use App\Domain\Values;
use App\Domain\WaitStep;
use DateTimeZone;
use Psr\Clock\ClockInterface;

final readonly class Simulate
{
    public function __construct(private Catalog $catalog, private ClockInterface $clock, private OwnerTimeZone $zone)
    {
    }

    public function __invoke(Sample $sample): Forecast|InvalidRule
    {
        $doc = DocumentCheck::check($sample->document, $this->catalog);
        if ($doc instanceof InvalidRule) {
            return $doc;
        }
        $input = $sample->values;
        $now = isset($input['time']) ? Calendar::instant($input['time']) : $this->clock->now();
        if ($now === null) {
            return new InvalidRule([new RuleProblem(['time'], 'Expected an absolute instant.')]);
        }
        $times = [];
        $schedule = $doc->trigger->schedule;
        if ($schedule !== null) {
            $next = $schedule->first($now, $this->zone->zone);
            while ($next !== null && count($times) < 10) {
                $times[] = $next->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
                $next = $schedule->next($next, $this->zone->zone);
            }
        }
        if (!$sample->dry) {
            return new Forecast($times, []);
        }
        $manual = is_array($input['inputs'] ?? null) ? $input['inputs'] : [];
        $problems = [];
        foreach ($doc->trigger->types as $name => $type) {
            if (
                array_key_exists($name, $manual)
                && !(new ToolInput($name, $type . '!', true))->accepts($manual[$name])
            ) {
                $problems[] = new RuleProblem(['inputs', $name], "Expected $type.");
            }
        }
        if ($problems !== []) {
            return new InvalidRule($problems);
        }
        $trigger = is_array($input['event'] ?? null) ? $input['event'] : [];
        if (isset($trigger['type']) && $trigger['type'] !== $doc->trigger->event) {
            return new Forecast($times, [['status' => 'NO_MATCH']]);
        }
        $trigger += ['kind' => $doc->trigger->kind->value, 'type' => $doc->trigger->event,
            'time' => $now->format(DATE_ATOM),
            'inputs' => $input['inputs'] ?? [], 'slot' => $now->format(DATE_ATOM)];
        $values = new Values(['trigger' => $trigger,
            'run' => ['id' => 'preview', 'ruleId' => 'preview', 'startedAt' => $now->format(DATE_ATOM)]]);
        $results = is_array($input['results'] ?? null) ? $input['results'] : [];
        $decisions = [];
        foreach ($doc->steps as $i => $step) {
            $raw = $doc->raw['steps'];
            $fields = is_array($raw) ? $raw[$i] : [];
            $missing = array_values(array_filter(
                Values::references($fields),
                fn (string $path): bool => $values->at($path) === null
            ));
            $status = 'WOULD_RUN';
            $result = null;
            if (!$values->hold($step->if, $now)) {
                $status = 'SKIPPED';
            } elseif ($step instanceof DelayStep) {
                $now = $step->duration->after($now);
            } elseif ($step instanceof CheckStep) {
                $result = $values->hold($step->conditions, $now);
                $status = $result ? 'PASSED' : 'STOPPED';
            } elseif ($step instanceof ActionStep && $step->reminder === null) {
                $status = 'STOPPED';
            } elseif ($step instanceof CallStep || $step instanceof WaitStep || $step instanceof ActionStep) {
                if (!array_key_exists($step->id, $results)) {
                    $status = 'UNKNOWN';
                    $missing[] = 'results.' . $step->id;
                }
                $result = $results[$step->id] ?? null;
            }
            $decisions[] = ['id' => $step->id, 'status' => $status,
                'arguments' => $values->resolve($fields), 'missing' => $missing];
            if (in_array($status, ['UNKNOWN', 'STOPPED'], true)) {
                break;
            }
            $values = $values->with($step->id, $result);
        }
        return new Forecast($times, $decisions);
    }
}
