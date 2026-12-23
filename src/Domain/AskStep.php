<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * `ask`: a question for the owner, with choices that carry the steps they run. The run does not wait
 * for the answer: the answer starts a run of its own (Decision). Its result is `{ id }`, the decision's.
 */
final readonly class AskStep implements Step
{
    /** @param list<Condition> $if */
    public function __construct(public string $id, public array $if, public Question $question)
    {
    }
}
