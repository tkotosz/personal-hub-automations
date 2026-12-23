<?php

declare(strict_types=1);

namespace App\Application\AnswerDecision\Data;

/**
 * The command: the choice by its number, and what the owner adds in words. From a button of the
 * notification it carries that button's key.
 */
final readonly class Answer
{
    /** @param bool $byOwner whether it is surely the owner who answers, not an agent */
    public function __construct(
        public string $id,
        public int $choice,
        public ?string $comment,
        public bool $byOwner,
        public bool $fromButton = false,
        public ?string $buttonKey = null,
    ) {
    }
}
