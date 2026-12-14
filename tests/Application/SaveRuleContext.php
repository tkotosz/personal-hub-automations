<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\SaveRule\Data\RuleInput;
use App\Application\SaveRule\SaveRule;
use App\Domain\InvalidRule;
use App\Domain\Rule;
use App\Domain\RuleProblem;
use App\Infrastructure\InMemory\InMemoryRules;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use Behat\Step\Then;
use Behat\Step\When;
use Symfony\Component\Yaml\Yaml;
use Turnout\Pipelines;
use Webmozart\Assert\Assert;

/** The steps of the SaveRule use case (features/save_rule.feature). */
final class SaveRuleContext implements Context
{
    public function __construct(
        private readonly Pipelines $pipelines,
        private readonly InMemoryRules $rules,
        private readonly AutomationsContext $automations,
        private readonly LastResult $lastResult,
    ) {
    }

    #[When('the owner writes the rule :name:')]
    public function theOwnerWritesTheRule(string $name, PyStringNode $document): void
    {
        $this->lastResult->value = $this->pipelines->run(
            SaveRule::class,
            new RuleInput(null, $name, Yaml::parse($document->getRaw()), null),
        );
    }

    #[When('the owner writes a rule of :count steps')]
    public function theOwnerWritesARuleOfSteps(int $count): void
    {
        $this->lastResult->value = $this->pipelines->run(SaveRule::class, new RuleInput(null, 'Long', [
            'trigger' => ['manual' => ['inputs' => []]],
            'steps' => array_fill(0, $count, ['delay' => '1m']),
        ], null));
    }

    #[When('the owner changes the rule :name to :newName:')]
    public function theOwnerChangesTheRule(string $name, string $newName, PyStringNode $document): void
    {
        $this->lastResult->value = $this->pipelines->run(
            SaveRule::class,
            new RuleInput($this->automations->rule($name)->id, $newName, Yaml::parse($document->getRaw()), null),
        );
    }

    #[Then('the rule is kept, on, notifying failures')]
    public function theRuleIsKeptOn(): void
    {
        $rule = $this->kept();
        Assert::true($rule->enabled);
        Assert::true($rule->notifyOnFailure);
    }

    #[Then('the rule is kept, off')]
    public function theRuleIsKeptOff(): void
    {
        Assert::false($this->kept()->enabled);
    }

    #[Then('the rule is refused:')]
    public function theRuleIsRefused(TableNode $problems): void
    {
        $refused = $this->lastResult->value;
        Assert::isInstanceOf($refused, InvalidRule::class);
        $found = array_map(
            static fn (RuleProblem $problem): array => [
                'path' => implode('.', $problem->path),
                'message' => $problem->message,
            ],
            $refused->problems,
        );
        Assert::same($found, $problems->getColumnsHash(), print_r($found, true));
    }

    #[Then('no rule is kept')]
    public function noRuleIsKept(): void
    {
        Assert::same($this->rules->page(10, 0)->totalCount, 0);
    }

    private function kept(): Rule
    {
        $rule = $this->lastResult->value;
        Assert::isInstanceOf($rule, Rule::class);
        $kept = $this->rules->get($rule->id);
        Assert::notNull($kept);

        return $kept;
    }
}
