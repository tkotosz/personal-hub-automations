<?php

declare(strict_types=1);

namespace App\Application\Shared;

use App\Domain\Announcements;
use App\Domain\AskStep;
use App\Domain\Chain;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use App\Domain\Decisions;
use App\Domain\DecisionStatus;
use App\Domain\Ids;
use App\Domain\Question;
use App\Domain\Run;
use App\Domain\Runs;
use App\Domain\RunStatus;
use App\Domain\Scheduler;
use App\Domain\StepRecord;
use App\Domain\Values;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use RuntimeException;

use function Safe\json_encode;

/**
 * The decisions as they go: asked (once for each key of whoever asks), answered (the chosen steps start
 * as a run of their own), opened again when that run did not work, expired, withdrawn. Each change is
 * announced, and the notification taken off the owner's devices once there is nothing left to answer.
 * Always inside the scheduler's transaction, so a decision and the run it starts are kept together.
 */
final readonly class DecisionDesk
{
    public function __construct(
        private Decisions $store,
        private Runs $runs,
        private Scheduler $scheduler,
        private Announcements $events,
        private ClockInterface $clock,
        private Ids $ids,
        private Chain $chain,
        private Lifetime $lifetime,
    ) {
    }

    /**
     * What an `ask` step asks, with what its run knows so far.
     *
     * @throws RuntimeException a store is down
     */
    public function fromRule(Run $run, AskStep $step): Decision
    {
        $values = $run->values();
        $raw = $run->snapshot->raw['trigger'] ?? null;

        return $this->ask(
            $step->question,
            "rule:$run->ruleId",
            $run->ruleName,
            $values,
            is_array($raw) ? self::named($raw) : ['manual' => []],
            array_map(static fn (StepRecord $record): string => $record->id, $run->steps),
            "$run->id:$step->id",
        );
    }

    /**
     * What an agent asks: there is nothing it could refer to.
     *
     * @throws RuntimeException a store is down
     */
    public function fromAgent(Question $question, string $agent): Decision
    {
        return $this->ask($question, "agent:$agent", $agent, new Values([]), ['manual' => []], [], $this->ids->next());
    }

    /**
     * @param array<string, mixed> $trigger
     * @param list<string> $before
     */
    private function ask(
        Question $question,
        string $source,
        string $askedBy,
        Values $values,
        array $trigger,
        array $before,
        string $otherwise,
    ): Decision {
        $key = self::text($values->resolve($question->key)) ?? '';
        $key = trim($key) === '' ? $otherwise : mb_substr($key, 0, 500);
        $asked = $this->store->asked($source, $key);
        if ($asked !== null) {
            return $asked;
        }
        $now = $this->clock->now();
        $link = self::text($values->resolve($question->link));
        $decision = new Decision(
            $this->ids->next(),
            $source,
            $key,
            $askedBy,
            mb_substr(self::text($values->resolve($question->question)) ?? '', 0, 200),
            self::text($values->resolve($question->text)),
            $link,
            $question->urgency,
            $question->choices,
            $trigger,
            $before,
            array_intersect_key(self::named($values->context), ['trigger' => true, 'steps' => true]),
            $this->ids->next(),
            $this->chain->current(),
            $now,
            $question->expiresIn?->after($now),
        );
        $this->keep($decision);
        $this->events->notify($decision->notification());

        return $decision;
    }

    /**
     * The owner chose. An unfinished run of an earlier answer goes no further.
     *
     * @param ?string $buttonKey given by a button of the notification: it must be this decision's
     * @throws RuntimeException a store is down
     */
    public function answer(
        string $id,
        int $choice,
        ?string $comment,
        ?string $buttonKey,
        bool $fromButton,
    ): Decision|DecisionRefused {
        $decision = $this->store->get($id);
        if ($decision === null) {
            return DecisionRefused::notFound();
        }
        if ($fromButton && !hash_equals($decision->buttonKey, $buttonKey ?? '')) {
            return new DecisionRefused('FORBIDDEN', 'This link is not from its notification. Answer it on its page.');
        }
        if ($decision->status !== DecisionStatus::Open) {
            return DecisionRefused::notOpen();
        }
        $chosen = $decision->choices[$choice] ?? null;
        if ($chosen === null) {
            return new DecisionRefused('NO_SUCH_CHOICE', 'It has no such choice.');
        }
        $document = $decision->document($choice);
        if ($document === null && $chosen->steps !== []) {
            return new DecisionRefused('NOT_READABLE', 'Its steps can no longer be read: withdraw it.');
        }
        $now = $this->clock->now();
        $this->stop($decision->runId, $now);
        $run = null;
        if ($document !== null) {
            $trace = $decision->trace ?? $this->chain->current();
            $run = Run::chosen($this->ids->next(), $decision, $choice, $document, $now, $trace);
            $run->cursor = $this->scheduler->cursor();
            $run->lifetime = $this->lifetime->days;
            $this->runs->start($run);
        }
        $comment = $comment === null || trim($comment) === '' ? null : mb_substr(trim($comment), 0, 2000);
        $decision->answer($choice, $comment, $run?->id, $now);
        $this->keep($decision);
        if (!$fromButton) {
            $this->events->withdraw($decision->withdrawal());
        }

        return $decision;
    }

    /**
     * @param ?string $source who may: only what it asked itself; null for the owner, who may always
     * @throws RuntimeException a store is down
     */
    public function withdraw(string $id, ?string $source): Decision|DecisionRefused
    {
        $decision = $this->store->get($id);
        if ($decision === null || ($source !== null && $decision->source !== $source)) {
            return DecisionRefused::notFound();
        }
        if ($decision->status !== DecisionStatus::Open) {
            return DecisionRefused::notOpen();
        }
        $decision->withdraw($this->clock->now());
        $this->keep($decision);
        $this->events->withdraw($decision->withdrawal());

        return $decision;
    }

    /**
     * The ones whose time is over end.
     *
     * @throws RuntimeException a store is down
     */
    public function due(DateTimeImmutable $now): void
    {
        foreach (array_keys($this->scheduler->due('decision', $now)) as $id) {
            $decision = $this->store->get($id);
            if ($decision === null || $decision->status !== DecisionStatus::Open) {
                $this->scheduler->forget($id);
                continue;
            }
            $decision->expire($now);
            $this->keep($decision);
            $this->events->withdraw($decision->withdrawal());
        }
    }

    /**
     * A run moved on: when it carries out the latest answer of a decision and did not work, or may not
     * have, the decision waits for the owner again; when it worked after all, it is settled.
     *
     * @throws RuntimeException a store is down
     */
    public function after(Run $run, DateTimeImmutable $now): void
    {
        $id = $run->decisionId();
        $decision = $id === null ? null : $this->store->get($id);
        if ($decision === null || $decision->runId !== $run->id) {
            return;
        }
        $open = $decision->status === DecisionStatus::Open;
        if (in_array($run->status, [RunStatus::Failed, RunStatus::TimedOut, RunStatus::Uncertain], true)) {
            $decision->reopen($run->status === RunStatus::Uncertain
                ? 'It may have worked: check it before you choose again.' : $run->error ?? 'It did not work.');
            $this->keep($decision);
            $this->events->notify($decision->failure());
        } elseif ($open && in_array($run->status, [RunStatus::Succeeded, RunStatus::Stopped], true)) {
            $decision->settle($now);
            $this->keep($decision);
            $this->events->withdraw($decision->withdrawal());
        }
    }

    private function stop(?string $runId, DateTimeImmutable $now): void
    {
        $run = $runId === null ? null : $this->runs->get($runId);
        if ($run !== null && !$run->status->finished()) {
            $run->finish(RunStatus::Cancelled, $now, 'The owner chose again.');
            $this->runs->save($run);
        }
    }

    private function keep(Decision $decision): void
    {
        $this->store->save($decision);
        $expires = $decision->status === DecisionStatus::Open ? $decision->expiresAt : null;
        if ($expires === null) {
            $this->scheduler->forget($decision->id);
        } else {
            $this->scheduler->plan($decision->id, 'decision', $expires);
        }
        $this->events->decision($decision);
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_scalar($value) => (string) $value,
            default => json_encode($value),
        };
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, mixed>
     */
    private static function named(array $value): array
    {
        $named = [];
        foreach ($value as $key => $item) {
            $named[(string) $key] = $item;
        }

        return $named;
    }
}
