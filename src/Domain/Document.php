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
    /** The most runs a rule may be given per hour by its `maxRunsPerHour`. */
    public const int MAX_RUNS_PER_HOUR = 1000;

    /**
     * @param array<string, mixed> $raw
     * @param int $maxRunsPerHour the rule's own limit (`maxRunsPerHour`, 1 to 1000; Run::MAX_STARTS_PER_HOUR
     *     when the document leaves it out)
     * @param non-empty-list<Step> $steps
     */
    public function __construct(
        public array $raw,
        public Trigger $trigger,
        public array $steps,
        public int $maxRunsPerHour,
    ) {
    }
}
