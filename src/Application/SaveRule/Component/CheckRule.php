<?php

declare(strict_types=1);

namespace App\Application\SaveRule\Component;

use App\Application\SaveRule\Data\CheckedRule;
use App\Application\SaveRule\Data\RuleInput;
use App\Domain\Catalog;
use App\Domain\DocumentCheck;
use App\Domain\InvalidRule;
use App\Domain\RuleProblem;

/**
 * The name (1 to 100 characters, not only spaces) and the document (against the catalog) checked;
 * every problem of both reported. The catalog can be unreadable: that throws.
 */
final readonly class CheckRule
{
    public function __construct(private Catalog $catalog)
    {
    }

    public function __invoke(RuleInput $input): CheckedRule|InvalidRule
    {
        $name = trim($input->name);
        $problems = $name === '' || mb_strlen($name) > 100
            ? [new RuleProblem(['name'], 'A name is 1 to 100 characters.')]
            : [];
        $document = DocumentCheck::check($input->document, $this->catalog);
        if ($document instanceof InvalidRule) {
            return new InvalidRule([...$problems, ...array_map(
                static fn (RuleProblem $problem): RuleProblem => new RuleProblem(
                    ['document', ...$problem->path],
                    $problem->message,
                ),
                $document->problems,
            )]);
        }

        return $problems !== [] ? new InvalidRule($problems) : new CheckedRule($input, $name, $document);
    }
}
