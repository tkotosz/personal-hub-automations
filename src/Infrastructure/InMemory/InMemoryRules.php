<?php

declare(strict_types=1);

namespace App\Infrastructure\InMemory;

use App\Application\ListRules\ReadModel\ListedRules;
use App\Application\ListRules\ReadModel\RulePage;
use App\Domain\Rule;
use App\Domain\Rules;
use App\Domain\TriggerKind;

/** The rules in memory: for the application tests. Kept as copies, as a database would. */
final class InMemoryRules implements Rules, ListedRules
{
    /** @var array<string, Rule> by id, oldest first */
    private array $rules = [];

    public function add(Rule $rule): Rule
    {
        $key = $rule->document->raw['ruleKey'] ?? null;
        foreach ($this->rules as $saved) {
            if ($key !== null && ($saved->document->raw['ruleKey'] ?? null) === $key) {
                return clone $saved;
            }
        }
        $this->rules[$rule->id] = clone $rule;
        return $rule;
    }

    public function save(Rule $rule): void
    {
        if (isset($this->rules[$rule->id])) {
            $this->rules[$rule->id] = clone $rule;
        }
    }

    public function get(string $id): ?Rule
    {
        return isset($this->rules[$id]) ? clone $this->rules[$id] : null;
    }

    public function delete(string $id): void
    {
        unset($this->rules[$id]);
    }

    public function enabled(TriggerKind $kind): array
    {
        return array_values(array_map(
            static fn (Rule $rule): Rule => clone $rule,
            array_filter(
                $this->rules,
                static fn (Rule $rule): bool => $rule->enabled && $rule->document->trigger->kind === $kind,
            ),
        ));
    }

    public function page(int $first, int $offset): RulePage
    {
        $rules = array_values($this->rules);
        usort(
            $rules,
            static fn (Rule $a, Rule $b): int => [mb_strtolower($a->name), $a->id]
                <=> [mb_strtolower($b->name), $b->id],
        );

        return new RulePage(
            array_map(static fn (Rule $rule): Rule => clone $rule, array_slice($rules, $offset, $first)),
            count($rules) > $offset + $first,
            count($rules),
        );
    }
}
