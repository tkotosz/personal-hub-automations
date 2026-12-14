<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\TakeEvent\Data\Taken;
use App\Infrastructure\InMemory\InMemoryRuns;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\Then;
use Behat\Step\When;
use Webmozart\Assert\Assert;

/** The steps of the TakeEvent use case (features/take_event.feature); the events arrive through AutomationsContext. */
final class TakeEventContext implements Context
{
    public function __construct(
        private readonly LastResult $lastResult,
        private readonly AutomationsContext $automations,
        private readonly InMemoryRuns $runs,
    ) {
    }

    #[When('the end of the run of :name arrives')]
    public function theEndOfTheRunOfArrives(string $name): void
    {
        $run = $this->runs->page($this->automations->rule($name)->id, null, 1, 0)->runs[0] ?? null;
        Assert::notNull($run, "$name ran");
        $this->automations->theEventArrivesWith('automations.run.finished', new PyStringNode([
            "id: {$run->id}",
            "ruleId: {$run->ruleId}",
            "status: {$run->status->value}",
        ], 0));
    }

    #[Then('the event started :count run')]
    #[Then('the event started :count runs')]
    public function theEventStarted(int $count): void
    {
        $taken = $this->lastResult->value;
        Assert::isInstanceOf($taken, Taken::class);
        Assert::same($taken->started, $count);
    }
}
