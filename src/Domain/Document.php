<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * A rule's document, checked: its trigger and its steps in order, and the document as it was
 * written (kept and answered as it came, JSON; the admin app shows it as YAML).
 */
final readonly class Document
{
    public const int MAX_STEPS = 50;

    /**
     * @param array<string, mixed> $raw
     * @param non-empty-list<Step> $steps
     */
    public function __construct(public array $raw, public Trigger $trigger, public array $steps)
    {
    }
}
