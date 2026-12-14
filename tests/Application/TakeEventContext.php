<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\TakeEvent\Data\Taken;
use Behat\Behat\Context\Context;
use Behat\Step\Then;
use Webmozart\Assert\Assert;

/** The steps of the TakeEvent use case (features/take_event.feature); the events arrive through AutomationsContext. */
final class TakeEventContext implements Context
{
    public function __construct(private readonly LastResult $lastResult)
    {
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
