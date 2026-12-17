<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\DeleteRule\Data\RuleToDelete;
use App\Application\DeleteRule\DeleteRule;
use App\Application\PurgeRuns\Data\PurgeRound;
use App\Application\PurgeRuns\PurgeRuns;
use App\Application\SwitchRule\Data\RuleSwitch;
use App\Application\SwitchRule\SwitchRule;
use App\Domain\Rule;
use App\Infrastructure\InMemory\InMemoryRules;
use App\Tests\Doubles\SettableClock;
use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Turnout\Pipelines;
use Webmozart\Assert\Assert;

/**
 * The steps of the SwitchRule, DeleteRule and PurgeRuns use cases (features/switch_rule.feature,
 * delete_rule.feature, purge_runs.feature).
 */
final class RulesContext implements Context
{
    public function __construct(
        private readonly Pipelines $pipelines,
        private readonly InMemoryRules $rules,
        private readonly SettableClock $clock,
        private readonly AutomationsContext $automations,
        private readonly LastResult $lastResult,
    ) {
    }

    #[When('the owner turns :name off')]
    public function theOwnerTurnsOff(string $name): void
    {
        $this->lastResult->value = $this->pipelines->run(
            SwitchRule::class,
            new RuleSwitch($this->automations->rule($name)->id, false),
        );
    }

    #[When('the owner turns :name on')]
    public function theOwnerTurnsOn(string $name): void
    {
        $this->lastResult->value = $this->pipelines->run(
            SwitchRule::class,
            new RuleSwitch($this->automations->rule($name)->id, true),
        );
    }

    #[Given('the rule :name paused itself')]
    public function theRulePausedItself(string $name): void
    {
        $rule = $this->automations->rule($name);
        $rule->pause('Started 20 times within an hour.', $this->clock->now());
        $this->rules->save($rule);
    }

    #[Then('the rule :name switched itself off')]
    public function theRuleSwitchedItselfOff(string $name): void
    {
        Assert::false($this->automations->rule($name)->enabled);
    }

    #[Then('the rule :name is on, not paused')]
    public function theRuleIsOnNotPaused(string $name): void
    {
        $rule = $this->automations->rule($name);
        Assert::true($rule->enabled);
        Assert::null($rule->pausedReason);
    }

    #[When('the owner deletes :name')]
    public function theOwnerDeletes(string $name): void
    {
        $this->lastResult->value = $this->pipelines->run(
            DeleteRule::class,
            new RuleToDelete($this->automations->rule($name)->id),
        );
        Assert::isInstanceOf($this->lastResult->value, Rule::class);
    }

    #[Then('the rule :name is gone')]
    public function theRuleIsGone(string $name): void
    {
        foreach ($this->rules->page(100, 0)->rules as $rule) {
            Assert::notSame($rule->name, $name);
        }
    }

    #[When('the old runs are purged')]
    public function theOldRunsArePurged(): void
    {
        $this->lastResult->value = $this->pipelines->run(PurgeRuns::class, new PurgeRound());
    }
}
