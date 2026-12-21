<?php

declare(strict_types=1);

namespace App\Tests\Doubles;

use App\Domain\CallAnswer;
use App\Domain\Services;
use App\Domain\Tool;
use RuntimeException;

/**
 * The services, as the tests script them: each tool answers what was set for it (data, userErrors,
 * or a failure, once or every time); every call is listed.
 */
final class StandInServices implements Services
{
    /** @var array<string, list<CallAnswer|RuntimeException>> answers by tool, the next first */
    private array $answers = [];

    /** @var array<string, CallAnswer|RuntimeException> the answer a tool gives when its list is used up */
    private array $always = [];

    /** @var list<array{tool: string, inputs: array<string, mixed>}> */
    public array $calls = [];

    public function answer(string $tool, CallAnswer|RuntimeException $answer, bool $always = true): void
    {
        if ($always) {
            $this->always[$tool] = $answer;
        } else {
            $this->answers[$tool][] = $answer;
        }
    }

    public function call(Tool $tool, array $inputs, ?string $key = null): CallAnswer
    {
        $this->calls[] = ['tool' => $tool->name, 'inputs' => $inputs];
        $queue = $this->answers[$tool->name] ?? [];
        $answer = array_shift($queue) ?? $this->always[$tool->name] ?? new CallAnswer([], []);
        $this->answers[$tool->name] = $queue;
        if ($answer instanceof RuntimeException) {
            throw $answer;
        }

        return $answer;
    }

    /** @return list<array<string, mixed>> the inputs of each call of a tool */
    public function callsOf(string $tool): array
    {
        return array_values(array_map(
            static fn (array $call): array => $call['inputs'],
            array_filter($this->calls, static fn (array $call): bool => $call['tool'] === $tool),
        ));
    }
}
