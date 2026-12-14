<?php

declare(strict_types=1);

namespace App\Application\Shared;

use DateTimeZone;

/** The owner's time zone (AUTOMATIONS_TIME_ZONE, Europe/Budapest by default): schedules are in it. */
final readonly class OwnerTimeZone
{
    public function __construct(public DateTimeZone $zone)
    {
    }
}
