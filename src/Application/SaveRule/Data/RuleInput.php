<?php

declare(strict_types=1);

namespace App\Application\SaveRule\Data;

/**
 * The command: a rule to write (no id) or to change (its id), its name, its document (as the API
 * took it, JSON), and whether a failed run notifies the owner (on when not given for a new rule;
 * kept as it was when not given for a change).
 */
final readonly class RuleInput
{
    public function __construct(
        public ?string $id,
        public string $name,
        public mixed $document,
        public ?bool $notifyOnFailure,
    ) {
    }
}
