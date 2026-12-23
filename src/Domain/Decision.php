<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * Something the owner decides: a question from a rule or an agent, and choices that each carry the
 * steps they run. What was known when it was asked (the trigger, the earlier steps' results) is kept
 * with it, so the chosen steps do what the question said, however late the answer is. What it asks
 * never changes. An answer whose steps did not work opens it again, with the error.
 */
final class Decision
{
    /** Ended ones are kept this many days: whoever asked reads the answer meanwhile. */
    public const int KEEP_DAYS = 90;
    /** A notification has at most two buttons, with short titles (personal-hub contract/notifications.md). */
    private const int BUTTONS = 2;
    private const int BUTTON_TITLE = 30;

    /**
     * @param non-empty-string $id
     * @param string $source who asked: `rule:<id>` or `agent:<name>`
     * @param string $askedBy the rule's name when it asked, or the agent's
     * @param non-empty-list<Choice> $choices
     * @param array<string, mixed> $trigger the asking rule's trigger, as written
     * @param list<string> $before the asking rule's steps the choices may refer to
     * @param array<string, mixed> $known their results and the trigger's values: `trigger`, `steps`
     * @param string $buttonKey what only the notification's buttons know
     * @param ?string $trace the trace it was asked in (Chain)
     */
    public function __construct(
        public readonly string $id,
        public readonly string $source,
        public readonly string $key,
        public readonly string $askedBy,
        public readonly string $question,
        public readonly ?string $text,
        public readonly ?string $link,
        public readonly Urgency $urgency,
        public readonly array $choices,
        public readonly array $trigger,
        public readonly array $before,
        public readonly array $known,
        public readonly string $buttonKey,
        public readonly ?string $trace,
        public readonly DateTimeImmutable $askedAt,
        public private(set) ?DateTimeImmutable $expiresAt,
        public private(set) DecisionStatus $status = DecisionStatus::Open,
        public private(set) ?int $choice = null,
        public private(set) ?string $comment = null,
        public private(set) ?DateTimeImmutable $endedAt = null,
        public private(set) ?string $runId = null,
        public private(set) ?string $error = null,
    ) {
    }

    /** The rule that asked; null when an agent did. */
    public function ruleId(): ?string
    {
        return str_starts_with($this->source, 'rule:') ? substr($this->source, 5) : null;
    }

    /** The owner chose; the run does what the choice says (none when it says nothing). */
    public function answer(int $choice, ?string $comment, ?string $runId, DateTimeImmutable $at): void
    {
        $this->choice = $choice;
        $this->comment = $comment;
        $this->runId = $runId;
        $this->error = null;
        $this->end(DecisionStatus::Answered, $at);
    }

    /** The chosen steps did not work, or may not have: it waits for the owner again, for as long as it takes. */
    public function reopen(string $error): void
    {
        $this->status = DecisionStatus::Open;
        $this->error = $error;
        $this->endedAt = null;
        $this->expiresAt = null;
    }

    /** The chosen steps worked after all (an unclear result the owner looked into). */
    public function settle(DateTimeImmutable $at): void
    {
        $this->error = null;
        $this->end(DecisionStatus::Answered, $at);
    }

    public function expire(DateTimeImmutable $at): void
    {
        $this->end(DecisionStatus::Expired, $at);
    }

    public function withdraw(DateTimeImmutable $at): void
    {
        $this->end(DecisionStatus::Withdrawn, $at);
    }

    private function end(DecisionStatus $status, DateTimeImmutable $at): void
    {
        $this->status = $status;
        $this->endedAt = $at;
    }

    /** What the choice's run goes through; null when the choice has no steps (or no such choice). */
    public function document(int $choice): ?Document
    {
        $steps = $this->choices[$choice]->steps ?? [];
        if ($steps === []) {
            return null;
        }
        $document = DocumentCheck::read([
            'version' => 2, 'trigger' => $this->trigger, 'before' => $this->before, 'steps' => $steps,
        ]);

        return $document instanceof Document ? $document : null;
    }

    /**
     * What the choice does, for the owner to read: each step as it was written, with the values it will
     * be given. A reference to what is known only then (a step of the choice itself) stays as written.
     *
     * @return list<array{kind: string, tool: ?string, destructive: bool, details: mixed, conditions: mixed}>
     */
    public function actions(int $choice): array
    {
        $known = new Values($this->known);
        $actions = [];
        foreach ($this->choices[$choice]->steps ?? [] as $step) {
            $kind = array_values(array_intersect(DocumentCheck::STEP_KINDS, array_keys($step)))[0] ?? '';
            $actions[] = [
                'kind' => $kind,
                'tool' => $kind === 'call' && is_string($step['call']) ? $step['call'] : null,
                'destructive' => ($step['allowDestructive'] ?? false) === true,
                'details' => $known->shown($kind === 'call' ? ($step['inputs'] ?? []) : ($step[$kind] ?? null)),
                'conditions' => $known->shown($step['if'] ?? null),
            ];
        }

        return $actions;
    }

    /** The question on the owner's devices, with a button for each choice when there are few and none deletes. */
    public function notification(): Notification
    {
        $buttons = count($this->choices) <= self::BUTTONS && array_all(
            $this->choices,
            static fn (Choice $choice): bool => !$choice->destructive()
                && mb_strlen($choice->label) <= self::BUTTON_TITLE,
        );

        return new Notification(
            $this->id,
            "decision:$this->id",
            $this->question,
            $this->text,
            $this->page(),
            $this->urgency,
            expiresAt: $this->expiresAt?->format(DATE_ATOM),
            group: $this->group(),
            actions: $buttons ? array_map(
                fn (int $index): array => [
                    'title' => $this->choices[$index]->label,
                    'link' => $this->page() . "/answer?choice=$index&key=" . rawurlencode($this->buttonKey),
                ],
                array_keys($this->choices),
            ) : [],
        );
    }

    /** That the answer did not work, once for each run. */
    public function failure(): Notification
    {
        return new Notification(
            $this->id,
            "decision:$this->id:$this->runId",
            "Did not work: $this->question",
            $this->error,
            $this->page(),
            Urgency::Normal,
            group: $this->group(),
        );
    }

    /** The question taken off the owner's devices: it was settled. */
    public function withdrawal(): Withdrawal
    {
        $answered = $this->status === DecisionStatus::Answered;
        $title = match ($this->status) {
            DecisionStatus::Expired => 'Expired',
            DecisionStatus::Withdrawn => 'Withdrawn',
            default => 'Answered',
        };

        return new Withdrawal(
            $this->id,
            "withdraw:decision:$this->id:$this->runId:{$this->status->value}",
            $this->group(),
            "$title: $this->question",
            $answered && $this->choice !== null ? $this->choices[$this->choice]->label ?? null : null,
        );
    }

    private function page(): string
    {
        return "/decisions/$this->id";
    }

    private function group(): string
    {
        return "decision:$this->id";
    }
}
