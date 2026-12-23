<?php

declare(strict_types=1);

use App\Tests\Application\AskOwnerContext;
use App\Tests\Application\AutomationsContext;
use App\Tests\Application\LimitsContext;
use App\Tests\Application\ManageReminderContext;
use App\Tests\Application\RulesContext;
use App\Tests\Application\RunRuleContext;
use App\Tests\Application\SaveRuleContext;
use App\Tests\Application\TakeEventContext;
use App\Tests\TestContainer;
use Behat\Config\Config;
use Behat\Config\Profile;
use Behat\Config\Suite;

// The application tests: the scenarios of features/ (one feature per use case, and the story
// highlight rule end to end), in the business's words, run through the use cases on the
// application's own container with the in-memory adapters and the catalog and services the
// scenarios script (TestContainer, made anew for each scenario). Behat gives each context, and
// each step, the services they name by type (`autowire`). Every context is listed here: the
// shared one first, then one per use case.
return new Config()->withProfile(
    new Profile('default')->withSuite(
        new Suite('application', [
            'services' => TestContainer::class . '::create',
            'autowire' => true,
        ])->withContexts(
            AutomationsContext::class,
            SaveRuleContext::class,
            TakeEventContext::class,
            RunRuleContext::class,
            RulesContext::class,
            LimitsContext::class,
            ManageReminderContext::class,
            AskOwnerContext::class,
        ),
    ),
);
