<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * How a condition compares its value: equal or not, one of a list or not, there at all (not
 * null, not empty), contains (text or list), greater or less (numbers, or times), and for times
 * within the last duration or older than it.
 */
enum Operator: string
{
    case Equals = 'equals';
    case NotEquals = 'notEquals';
    case In = 'in';
    case NotIn = 'notIn';
    case Exists = 'exists';
    case HasAny = 'hasAny';
    case HasPhrase = 'hasPhrase';
    case LacksPhrase = 'lacksPhrase';
    case Contains = 'contains';
    case Matches = 'matches';
    case GreaterThan = 'greaterThan';
    case LessThan = 'lessThan';
    case Within = 'within';
    case OlderThan = 'olderThan';
}
