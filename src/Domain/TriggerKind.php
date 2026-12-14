<?php

declare(strict_types=1);

namespace App\Domain;

/** What starts a rule: an event of a type, a schedule, or only the owner's hand. */
enum TriggerKind: string
{
    case Event = 'event';
    case Schedule = 'schedule';
    case Manual = 'manual';
}
