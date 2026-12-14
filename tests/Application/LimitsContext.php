<?php

declare(strict_types=1);

namespace App\Tests\Application;

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\When;

/** The steps of the limits (features/limits.feature): many events in a short time. */
final class LimitsContext implements Context
{
    public function __construct(private readonly AutomationsContext $automations)
    {
    }

    #[When(':count activities are imported within an hour')]
    public function activitiesAreImported(int $count): void
    {
        for ($activity = 1; $activity <= $count; ++$activity) {
            $this->automations->theEventArrivesWith(
                'activities.activity.imported',
                new PyStringNode(["id: a$activity"], 0),
            );
            $this->automations->minutesPass(1);
        }
    }
}
