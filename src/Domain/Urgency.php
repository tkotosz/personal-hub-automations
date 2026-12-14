<?php

declare(strict_types=1);

namespace App\Domain;

/** How urgent a notification is (personal-hub contract/notifications.md). */
enum Urgency: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
}
