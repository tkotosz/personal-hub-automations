<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Where a decision is: OPEN (it waits for the owner; again so when the chosen steps did not work), and
 * the ends: ANSWERED, EXPIRED (nobody answered in time), WITHDRAWN (it no longer matters).
 */
enum DecisionStatus: string
{
    case Open = 'OPEN';
    case Answered = 'ANSWERED';
    case Expired = 'EXPIRED';
    case Withdrawn = 'WITHDRAWN';
}
