<?php

declare(strict_types=1);

namespace App\Application\SaveRule\Data;

use App\Domain\Document;

/** A rule's name and document, checked. */
final readonly class CheckedRule
{
    public function __construct(public RuleInput $input, public string $name, public Document $document)
    {
    }
}
