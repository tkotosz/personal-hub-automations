<?php

declare(strict_types=1);

namespace App\Presentation\Events;

/**
 * The events the service listens to: its queue on the `events` exchange (named after the service;
 * the platform lets its broker user use only `automations` and `automations.*`) bound to every
 * event type (`service.entity.action`): any of them can start a rule or end a run's wait, and the
 * ones no rule wants are dropped (the hub's volume is small). `db:migrate` declares them; the
 * worker consumes them.
 */
final readonly class Subscriptions
{
    public const string QUEUE = 'automations';

    /** @var list<string> */
    public const array PATTERNS = ['*.*.*'];
}
