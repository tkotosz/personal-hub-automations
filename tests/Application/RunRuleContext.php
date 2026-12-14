<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\RunRule\Data\HandRun;
use App\Application\RunRule\RunRule;
use App\Domain\InvalidRule;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\Then;
use Behat\Step\When;
use Symfony\Component\Yaml\Yaml;
use Turnout\Pipelines;
use Webmozart\Assert\Assert;

/** The steps of the RunRule use case (features/run_rule.feature). */
final class RunRuleContext implements Context
{
    public function __construct(
        private readonly Pipelines $pipelines,
        private readonly AutomationsContext $automations,
        private readonly LastResult $lastResult,
    ) {
    }

    #[When('the owner runs :name with:')]
    public function theOwnerRuns(string $name, PyStringNode $inputs): void
    {
        $named = [];
        foreach ((array) Yaml::parse($inputs->getRaw()) as $key => $value) {
            $named[(string) $key] = $value;
        }
        $this->lastResult->value = $this->pipelines->run(
            RunRule::class,
            new HandRun($this->automations->rule($name)->id, $named),
        );
    }

    #[Then('the run is refused: :message')]
    public function theRunIsRefused(string $message): void
    {
        $refused = $this->lastResult->value;
        Assert::isInstanceOf($refused, InvalidRule::class);
        Assert::same($refused->problems[0]->message, $message);
    }
}
