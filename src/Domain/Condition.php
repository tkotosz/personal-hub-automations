<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * One comparison of a rule: a value (usually a reference, `{{ steps.activity.activity.sport }}`),
 * an operator and what it is compared with (a list for `in`, a duration for `within`, true or
 * false for `exists`). A `check` step, and a step's `if`, hold when all their conditions hold.
 */
final readonly class Condition
{
    public function __construct(public mixed $value, public Operator $operator, public mixed $operand)
    {
    }
}
