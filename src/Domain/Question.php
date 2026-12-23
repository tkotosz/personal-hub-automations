<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * What is asked of the owner, checked but not asked yet: its texts may still hold references. The
 * key, when given, names what it is about: the same asker asks once for each.
 */
final readonly class Question
{
    public const int MAX_CHOICES = 5;
    /** The most steps one choice runs. */
    public const int MAX_STEPS = 10;

    /** @param non-empty-list<Choice> $choices */
    public function __construct(
        public string $question,
        public ?string $text,
        public ?string $link,
        public ?string $key,
        public ?Duration $expiresIn,
        public Urgency $urgency,
        public array $choices,
    ) {
    }
}
