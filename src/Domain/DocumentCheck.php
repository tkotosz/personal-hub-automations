<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

use function Safe\preg_match;

/**
 * A rule's document read and checked. Its shape: a `trigger` (`event: <type>`, `schedule:
 * { every, at }`, or `manual: { inputs: [...] }`) and 1 to 50 `steps`, each with an optional `id`
 * and `if`, and exactly one of `call`, `check`, `wait`, `delay`, `notify`, `reminder`, `stop`, `ask`; an
 * optional `maxRunsPerHour` (1 to 1000, default 20). The steps of an `ask` step's choices are read the
 * same way; kept by themselves (Decision), their document names in `before` the steps that came
 * before them. With the catalog, also
 * what a rule must not get wrong: an event no service publishes, a tool no service offers, an
 * input the tool does not have or a required one missing, a destructive tool not allowed, a
 * reference to a step that does not come before. Every problem is reported, not only the first.
 * Without the catalog (a rule kept earlier, read back), only the shape: a tool gone since then
 * fails its step when the run reaches it.
 */
final class DocumentCheck
{
    public const array STEP_KINDS = ['call', 'check', 'wait', 'delay', 'notify', 'stop', 'reminder', 'ask'];
    private const array STEP_KEYS = [
        'call' => ['inputs', 'allowDestructive', 'acceptErrors', 'retryErrors'],
        'check' => [],
        'wait' => ['timeout'],
        'delay' => [],
        'notify' => [], 'stop' => [], 'reminder' => [], 'ask' => [],
    ];

    /** @var list<RuleProblem> */
    private array $problems = [];

    /** @var list<string> the ids of the steps read so far */
    private array $earlier = [];
    /** @var list<string> */
    private array $ids = [];

    /** @param bool $answer whether the steps read are a choice's of a question, not a rule's */
    private function __construct(private readonly ?Catalog $catalog, private bool $answer = false)
    {
    }

    /**
     * The document checked against the catalog: the rule's, or every problem it has.
     *
     * @throws RuntimeException the catalog cannot be read
     */
    public static function check(mixed $raw, Catalog $catalog): Document|InvalidRule
    {
        return new self($catalog)->document($raw);
    }

    /** A document kept earlier, read back: its shape only (the catalog may have changed since). */
    public static function read(mixed $raw): Document|InvalidRule
    {
        return new self(null)->document($raw);
    }

    /**
     * A question asked by itself, not by a rule: checked as an `ask` step is, with nothing to refer to
     * but the choice's own steps.
     *
     * @throws RuntimeException the catalog cannot be read
     */
    public static function question(mixed $raw, Catalog $catalog): Question|InvalidRule
    {
        $check = new self($catalog);
        if (is_array($raw)) {
            if (Privacy::clean($raw) !== $raw) {
                $check->problem([], 'Credentials cannot be stored in a question.');
            }
            $check->references(self::withoutSteps($raw), [], Trigger::manual([]));
        }
        $question = $check->ask($raw, [], Trigger::manual([]));

        return $question === null || $check->problems !== []
            ? new InvalidRule($check->problems !== [] ? $check->problems : [new RuleProblem([], 'No question.')])
            : $question;
    }

    private function document(mixed $raw): Document|InvalidRule
    {
        if (!is_array($raw) || array_is_list($raw)) {
            return new InvalidRule([new RuleProblem([], 'A rule is a map with a trigger and steps.')]);
        }
        /** @var array<string, mixed> $raw */
        $this->unknownKeys($raw, ['version', 'trigger', 'steps', 'ruleKey', 'maxRunsPerHour', 'before'], []);
        if (array_key_exists('version', $raw) && $raw['version'] !== 2) {
            $this->problem(['version'], 'Use version 2.');
        }
        if (Privacy::clean($raw) !== $raw) {
            $this->problem([], 'Credentials cannot be stored in a rule.');
        }
        if (
            array_key_exists('ruleKey', $raw) && (
            !is_string($raw['ruleKey']) || preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $raw['ruleKey']) !== 1
            )
        ) {
            $this->problem(['ruleKey'], 'A rule key is 1 to 100 letters, digits, dots, underscores or dashes.');
        }
        $limit = $raw['maxRunsPerHour'] ?? Run::MAX_STARTS_PER_HOUR;
        if (!is_int($limit) || $limit < 1 || $limit > Document::MAX_RUNS_PER_HOUR) {
            $this->problem(
                ['maxRunsPerHour'],
                'maxRunsPerHour is a whole number from 1 to ' . Document::MAX_RUNS_PER_HOUR . '.',
            );
            $limit = Run::MAX_STARTS_PER_HOUR;
        }
        $trigger = $this->trigger($raw['trigger'] ?? null);
        $before = $raw['before'] ?? null;
        if ($before !== null && $this->catalog === null && is_array($before)) {
            $this->answer = true;
            $this->ids = $this->earlier = array_values(array_filter($before, is_string(...)));
        } elseif (array_key_exists('before', $raw)) {
            $this->problem(['before'], 'Unknown key before here.');
        }
        $steps = $this->steps($raw['steps'] ?? null, ['steps'], $trigger, 'A rule', Document::MAX_STEPS);
        if ($this->problems !== [] || $trigger === null || $steps === []) {
            return new InvalidRule(
                $this->problems !== [] ? $this->problems : [new RuleProblem([], 'The rule has no steps.')],
            );
        }

        return new Document($raw + ['version' => 2], $trigger, $steps, $limit);
    }

    /**
     * @param list<string> $path where the list is in the document
     * @return list<Step>
     */
    private function steps(mixed $list, array $path, ?Trigger $trigger, string $whose, int $most): array
    {
        if (!is_array($list) || !array_is_list($list) || $list === []) {
            $this->problem($path, "$whose has a list of 1 to $most steps.");

            return [];
        }
        if (count($list) > $most) {
            $this->problem($path, "$whose has at most $most steps.");

            return [];
        }
        $steps = [];
        foreach ($list as $index => $step) {
            $parsed = $this->step($step, $index, [...$path, (string) $index], $trigger);
            if ($parsed instanceof NotifyStep && $parsed->once && $index !== array_key_last($list)) {
                $this->problem([...$path, (string) $index, 'notify', 'once'], 'A one-time alert must be last.');
            }
            $steps[] = $parsed;
        }

        return array_values(array_filter($steps, static fn (?Step $step): bool => $step !== null));
    }

    /**
     * A question for the owner: its texts, and its choices with the steps each runs.
     *
     * @param list<string> $path
     */
    private function ask(mixed $raw, array $path, ?Trigger $trigger): ?Question
    {
        if (!is_array($raw) || !is_string($raw['question'] ?? null) || trim($raw['question']) === '') {
            return $this->problem($path, 'ask has a question and choices, and may have text, link, key, expiresIn '
                . 'and urgency.');
        }
        $this->unknownKeys($raw, ['question', 'text', 'link', 'key', 'expiresIn', 'urgency', 'choices'], $path);
        foreach (['text', 'key'] as $name) {
            if (isset($raw[$name]) && !is_string($raw[$name])) {
                $this->problem([...$path, $name], "$name is a text.");
            }
        }
        $link = $raw['link'] ?? null;
        if ($link !== null && !Notification::link($link)) {
            $this->problem([...$path, 'link'], 'link is a path in the admin app, starting with /.');
        }
        $expires = Duration::from($raw['expiresIn'] ?? null);
        if (isset($raw['expiresIn']) && $expires === null) {
            $this->problem([...$path, 'expiresIn'], 'expiresIn is a duration (2h, 14d).');
        }
        $urgency = Urgency::tryFrom(is_string($raw['urgency'] ?? null) ? $raw['urgency'] : 'normal');
        if ($urgency === null) {
            $this->problem([...$path, 'urgency'], 'urgency is low, normal or high.');
        }
        $list = $raw['choices'] ?? null;
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > Question::MAX_CHOICES) {
            return $this->problem(
                [...$path, 'choices'],
                'choices is a list of 1 to ' . Question::MAX_CHOICES . ' { label, do }.',
            );
        }
        $choices = [];
        foreach ($list as $index => $choice) {
            $choices[] = $this->choice($choice, [...$path, 'choices', (string) $index], $trigger);
        }
        $labels = array_map(static fn (?Choice $choice): ?string => $choice?->label, $choices);
        if (count(array_unique($labels)) !== count($labels)) {
            $this->problem([...$path, 'choices'], 'Each choice has a label of its own.');
        }
        $choices = array_values(array_filter($choices, static fn (?Choice $choice): bool => $choice !== null));

        return $choices === [] ? null : new Question(
            $raw['question'],
            is_string($raw['text'] ?? null) ? $raw['text'] : null,
            is_string($link) ? $link : null,
            is_string($raw['key'] ?? null) ? $raw['key'] : null,
            $expires,
            $urgency ?? Urgency::Normal,
            $choices,
        );
    }

    /** @param list<string> $path */
    private function choice(mixed $raw, array $path, ?Trigger $trigger): ?Choice
    {
        $label = is_array($raw) ? ($raw['label'] ?? null) : null;
        if (!is_array($raw) || !is_string($label) || trim($label) === '' || mb_strlen($label) > 60) {
            return $this->problem($path, 'A choice is { label, do }: a label of 1 to 60 characters and its steps.');
        }
        $this->unknownKeys($raw, ['label', 'do'], $path);
        if (Values::references($label) !== []) {
            $this->problem([...$path, 'label'], 'A label is the same every time: put what changes into the question.');
        }
        $steps = $raw['do'] ?? [];
        if ($steps !== []) {
            // the choices don't know of each other's steps, only of what came before the question
            $inner = new self($this->catalog, true);
            $inner->ids = $this->ids;
            $inner->earlier = $this->earlier;
            $inner->steps($steps, [...$path, 'do'], $trigger, 'A choice', Question::MAX_STEPS);
            $this->problems = [...$this->problems, ...$inner->problems];
        }

        /** @var list<array<string, mixed>> $kept */
        $kept = is_array($steps) ? array_values(array_filter($steps, is_array(...))) : [];

        return new Choice(trim($label), $kept);
    }

    /**
     * A question without its choices' steps, whose references are checked with the steps.
     *
     * @param array<array-key, mixed> $ask
     * @return array<array-key, mixed>
     */
    private static function withoutSteps(array $ask): array
    {
        unset($ask['choices']);

        return $ask;
    }

    /** @param list<Condition> $if
     * @param list<string> $path
     */
    private function reminder(string $id, array $if, mixed $raw, array $path): ?ActionStep
    {
        if (!is_array($raw) || array_is_list($raw)) {
            return $this->problem([...$path, 'reminder'], 'Expected a reminder definition.');
        }
        /** @var array<string,mixed> $fields */
        $fields = $raw;
        foreach (ReminderSpec::problems($fields, true) as $problem) {
            $this->problem([...$path, 'reminder', ...$problem->path], $problem->message);
        }
        return new ActionStep($id, $if, $fields);
    }

    private function trigger(mixed $raw): ?Trigger
    {
        if (!is_array($raw) || count($raw) !== 1) {
            $this->problem(['trigger'], 'The trigger is one of event, schedule or manual.');

            return null;
        }
        $kind = array_key_first($raw);
        $value = $raw[$kind];

        return match ($kind) {
            'event' => $this->eventTrigger($value),
            'schedule' => $this->scheduleTrigger($value),
            'manual' => $this->manualTrigger($value),
            default => $this->problem(['trigger'], 'The trigger is one of event, schedule or manual.'),
        };
    }

    private function eventTrigger(mixed $type): ?Trigger
    {
        $type = $this->eventType($type, ['trigger', 'event']);

        return $type === null ? null : Trigger::event($type);
    }

    private function scheduleTrigger(mixed $raw): ?Trigger
    {
        $schedule = Timing::from($raw);
        if ($schedule === null) {
            return $this->problem(
                ['trigger', 'schedule'],
                'Choose an absolute at, a five-field cron or an interval every (1m to 366d).',
            );
        }

        return Trigger::schedule($schedule);
    }

    private function manualTrigger(mixed $raw): ?Trigger
    {
        $inputs = is_array($raw) ? ($raw['inputs'] ?? []) : null;
        $types = [];
        if (is_array($inputs) && !array_is_list($inputs)) {
            foreach ($inputs as $name => $type) {
                if (!is_string($name) || !in_array($type, ['ID', 'Int', 'Float', 'String', 'Boolean', 'JSON'], true)) {
                    $this->problem(
                        ['trigger', 'manual', 'inputs', (string)$name],
                        'Expected ID, Int, Float, String, Boolean or JSON.'
                    );
                    continue;
                }
                $types[$name] = $type;
            }
            $inputs = array_keys($types);
        }
        if (
            !is_array($raw) || !is_array($inputs) || !array_is_list($inputs)
            || array_filter($inputs, fn (mixed $name): bool => !$this->isName($name)) !== []
        ) {
            return $this->problem(
                ['trigger', 'manual'],
                'A manual trigger is { inputs: [name, …] }: the names a run by hand gives (letters, digits, _).',
            );
        }
        $this->unknownKeys($raw, ['inputs'], ['trigger', 'manual']);

        /** @var list<string> $inputs */
        return Trigger::manual($inputs, $types);
    }

    /** @param list<string> $path */
    private function step(mixed $raw, int $index, array $path, ?Trigger $trigger): ?Step
    {
        if (!is_array($raw) || array_is_list($raw)) {
            return $this->problem($path, 'Use a map with one of ' . self::kinds() . '.');
        }
        $kinds = array_values(array_intersect(self::STEP_KINDS, array_keys($raw)));
        if (count($kinds) !== 1) {
            return $this->problem($path, 'Choose exactly one of ' . self::kinds() . '.');
        }
        $kind = $kinds[0];
        $this->unknownKeys($raw, ['id', 'if', $kind, ...self::STEP_KEYS[$kind]], $path);
        if ($this->answer && $kind === 'ask') {
            return $this->problem([...$path, 'ask'], 'A choice cannot ask again.');
        }
        $unnamed = ($this->answer ? 'do' : 'step') . ($index + 1);
        $id = $raw['id'] ?? $unnamed;
        if (!$this->isName($id) || in_array($id, $this->ids, true)) {
            $this->problem(
                [...$path, 'id'],
                'A step id is letters, digits and _, starting with a letter, and unique in the rule.',
            );
            $id = $unnamed;
        }
        /** @var string $id */
        $this->ids[] = $id;
        $ask = $raw['ask'] ?? null;
        $this->references(is_array($ask) ? ['ask' => self::withoutSteps($ask)] + $raw : $raw, $path, $trigger);
        $if = array_key_exists('if', $raw) ? $this->conditions($raw['if'], [...$path, 'if']) : [];
        $step = match ($kind) {
            'call' => $this->call($id, $if, $raw, $path, $trigger),
            'check' => new CheckStep($id, $if, $this->conditions($raw['check'], [...$path, 'check'])),
            'wait' => $this->wait($id, $if, $raw, $path),
            'delay' => $this->delay($id, $if, $raw['delay'], $path),
            'stop' => $raw['stop'] === true ? new ActionStep($id, $if, null)
                : $this->problem([...$path, 'stop'], 'Use stop: true.'),
            'reminder' => $this->reminder($id, $if, $raw['reminder'], $path),
            'ask' => ($question = $this->ask($ask, [...$path, 'ask'], $trigger)) === null
                ? null : new AskStep($id, $if, $question),
            default => $this->notify($id, $if, $raw['notify'], [...$path, 'notify']),
        };
        if (
            $step instanceof CallStep || $step instanceof WaitStep || $step instanceof CheckStep
            || $step instanceof AskStep
            || ($step instanceof ActionStep && $step->reminder !== null)
        ) {
            $this->earlier[] = $id;
        }

        return $step;
    }

    /**
     * @param list<Condition> $if
     * @param array<array-key, mixed> $raw
     * @param list<string> $path
     */
    private function call(string $id, array $if, array $raw, array $path, ?Trigger $trigger): ?CallStep
    {
        $name = $raw['call'];
        $inputs = array_key_exists('inputs', $raw) ? $raw['inputs'] : [];
        $allow = $raw['allowDestructive'] ?? false;
        $accept = $raw['acceptErrors'] ?? [];
        $retry = $raw['retryErrors'] ?? [];
        if (!is_string($name) || $name === '') {
            return $this->problem([...$path, 'call'], 'call names a tool (wornways_render).');
        }
        if (!is_array($inputs) || ($inputs !== [] && array_is_list($inputs))) {
            $this->problem([...$path, 'inputs'], 'inputs is a map of the tool\'s input names to values.');
            $inputs = [];
        }
        if (!is_bool($allow)) {
            $this->problem([...$path, 'allowDestructive'], 'allowDestructive is true or false.');
            $allow = false;
        }
        if (!is_array($accept) || !array_is_list($accept) || array_filter($accept, is_string(...)) !== $accept) {
            $accept = [];
            $this->problem([...$path, 'acceptErrors'], 'acceptErrors is a list of userError codes (NOT_FOUND).');
        }
        if (!is_array($retry) || !array_is_list($retry) || array_filter($retry, is_string(...)) !== $retry) {
            $retry = [];
            $this->problem(
                [...$path, 'retryErrors'],
                'retryErrors is a list of userError codes (NOT_IN_LIBRARY).',
            );
        }
        /** @var array<string, mixed> $inputs */
        /** @var list<string> $accept */
        /** @var list<string> $retry */
        $both = array_values(array_intersect($accept, $retry));
        if ($both !== []) {
            $this->problem(
                [...$path, 'retryErrors'],
                'A userError code is either accepted or retried, not both: ' . implode(', ', $both) . '.',
            );
        }
        if (str_starts_with($name, 'automations_')) {
            $this->problem([...$path, 'call'], 'Use local actions instead of calling Automations.');
        }
        $tool = $this->catalog?->tool($name);
        if ($this->catalog !== null && $tool === null) {
            $this->problem([...$path, 'call'], "No service offers the tool $name.");
        }
        if ($tool !== null) {
            foreach (array_keys($inputs) as $input) {
                if ($tool->input($input) === null) {
                    $this->problem([...$path, 'inputs', $input], "$name has no input $input.");
                }
            }
            foreach ($tool->inputs as $input) {
                $value = $inputs[$input->name] ?? null;
                $matches = true;
                if (
                    is_string($value) && preg_match(Values::ONLY_A_REFERENCE, $value, $ref) === 1
                    && str_starts_with($ref[1] ?? '', 'trigger.inputs.')
                ) {
                    $source = $trigger->types[substr($ref[1], 15)] ?? null;
                    $target = rtrim($input->type, '!');
                    $matches = $source === null || $target === 'JSON' || $source === 'JSON' || $source === $target
                        || ($source === 'Int' && $target === 'Float')
                        || ($target === 'ID' && in_array($source, ['String', 'Int'], true));
                }
                if (array_key_exists($input->name, $inputs) && (!$matches || !$input->accepts($value, true))) {
                    $this->problem([...$path, 'inputs', $input->name], "Expected $input->type.");
                }
                if ($input->required && !array_key_exists($input->name, $inputs)) {
                    $this->problem([...$path, 'inputs'], "$name needs the input {$input->name} ({$input->type}).");
                }
            }
            if ($tool->destructive && !$allow) {
                $this->problem(
                    [...$path, 'allowDestructive'],
                    "$name is destructive: the step runs it only with allowDestructive: true.",
                );
            }
        }

        return new CallStep($id, $if, $name, $inputs, $allow, $accept, $retry);
    }

    /**
     * @param list<Condition> $if
     * @param array<array-key, mixed> $raw
     * @param list<string> $path
     */
    private function wait(string $id, array $if, array $raw, array $path): ?WaitStep
    {
        $list = $raw['wait'];
        $list = is_array($list) && !array_is_list($list) ? [$list] : $list;
        $timeout = Duration::from($raw['timeout'] ?? '1d');
        if ($timeout === null || $timeout->seconds > Run::MAX_DAYS * 86400) {
            $this->problem(
                [...$path, 'timeout'],
                'timeout is a duration up to ' . Run::MAX_DAYS . 'd (30s, 15m, 2h, 2d).',
            );
        }
        $events = [];
        if (!is_array($list) || $list === []) {
            return $this->problem(
                [...$path, 'wait'],
                'wait is an event to wait for ({ event, match }), or a list of them.',
            );
        }
        foreach ($list as $index => $one) {
            $at = [...$path, 'wait', (string) $index];
            $match = is_array($one) ? ($one['match'] ?? []) : null;
            if (!is_array($one) || !is_array($match) || ($match !== [] && array_is_list($match))) {
                $this->problem($at, 'An event to wait for is { event: <type>, match: { <field>: <value> } }.');
                continue;
            }
            $this->unknownKeys($one, ['event', 'match'], $at);
            $type = $this->eventType($one['event'] ?? null, [...$at, 'event']);
            if ($type !== null) {
                /** @var array<string, mixed> $match */
                $events[] = new WaitFor($type, $match);
            }
        }

        return $events === [] || $timeout === null ? null : new WaitStep($id, $if, $events, $timeout);
    }

    /**
     * @param list<Condition> $if
     * @param list<string> $path
     */
    private function delay(string $id, array $if, mixed $raw, array $path): ?DelayStep
    {
        $duration = Duration::from($raw);
        if ($duration === null || $duration->seconds > Run::MAX_DAYS * 86400) {
            return $this->problem(
                [...$path, 'delay'],
                'delay is a duration up to ' . Run::MAX_DAYS . 'd (30s, 15m, 2h, 2d).',
            );
        }

        return new DelayStep($id, $if, $duration);
    }

    /**
     * @param list<Condition> $if
     * @param list<string> $path
     */
    private function notify(string $id, array $if, mixed $raw, array $path): ?NotifyStep
    {
        if (!is_array($raw) || !is_string($raw['title'] ?? null) || trim($raw['title']) === '') {
            return $this->problem(
                $path,
                'notify has a title, and may have text, link (an admin path, /videos), urgency and once.',
            );
        }
        $keys = ['title', 'text', 'link', 'urgency', 'once', 'oncePer', 'channels', 'expiresIn'];
        $this->unknownKeys($raw, $keys, $path);
        $channels = $raw['channels'] ?? null;
        $expires = Duration::from($raw['expiresIn'] ?? null);
        if ($channels !== null && !Notification::channel($channels)) {
            $this->problem([...$path, 'channels'], 'Unknown notification channels.');
        }
        if (isset($raw['expiresIn']) && $expires === null) {
            $this->problem([...$path, 'expiresIn'], 'Expected a duration.');
        }
        $key = $raw['oncePer'] ?? null;
        if (
            array_key_exists('oncePer', $raw) && (
            !is_string($key) || preg_match(Values::ONLY_A_REFERENCE, $key) !== 1 || array_key_exists('once', $raw)
            )
        ) {
            $this->problem([...$path, 'oncePer'], 'Use one reference for oncePer and omit once.');
        }
        if ($this->answer && (array_key_exists('once', $raw) || array_key_exists('oncePer', $raw))) {
            $this->problem([...$path, 'once'], 'A choice runs once anyway: omit once and oncePer.');
        }
        $once = $raw['once'] ?? false;
        if (array_key_exists('once', $raw) && !is_bool($raw['once'])) {
            $this->problem([...$path, 'once'], 'once takes true or false.');
        }
        $text = $raw['text'] ?? null;
        $link = $raw['link'] ?? null;
        $urgency = Urgency::tryFrom(is_string($raw['urgency'] ?? null) ? $raw['urgency'] : 'normal');
        if ($text !== null && !is_string($text)) {
            $this->problem([...$path, 'text'], 'text is a text.');
        }
        if ($link !== null && (!is_string($link) || !Notification::link($link))) {
            $this->problem([...$path, 'link'], 'link is a path in the admin app, starting with /.');
        }
        if ($urgency === null) {
            $this->problem([...$path, 'urgency'], 'urgency is low, normal or high.');
        }

        return new NotifyStep(
            $id,
            $if,
            $raw['title'],
            is_string($text) ? $text : null,
            is_string($link) ? $link : null,
            $urgency ?? Urgency::Normal,
            $once === true,
            is_string($key) ? $key : null,
            is_string($channels) ? $channels : null,
            $expires,
        );
    }

    /**
     * @param list<string> $path
     * @return list<Condition>
     */
    private function conditions(mixed $raw, array $path): array
    {
        $raw = is_array($raw) && !array_is_list($raw) ? [$raw] : $raw;
        if (!is_array($raw) || $raw === []) {
            $this->problem($path, 'Conditions are a list of { value, <operator>: <operand> }.');

            return [];
        }
        $conditions = [];
        foreach ($raw as $index => $one) {
            $at = [...$path, (string) $index];
            $operators = is_array($one)
                ? array_values(array_filter(array_map(
                    static fn (int|string $key): ?Operator => Operator::tryFrom((string) $key),
                    array_keys($one),
                )))
                : [];
            if (!is_array($one) || !array_key_exists('value', $one) || count($operators) !== 1 || count($one) !== 2) {
                $this->problem(
                    $at,
                    'A condition is { value: <value>, <operator>: <operand> } with one operator of: '
                    . implode(', ', array_map(static fn (Operator $o): string => $o->value, Operator::cases())) . '.',
                );
                continue;
            }
            $operator = $operators[0];
            $operand = $one[$operator->value];
            if (in_array($operator, [Operator::In, Operator::NotIn], true) && !is_array($operand)) {
                $this->problem([...$at, $operator->value], "$operator->value takes a list.");
            }
            if (
                in_array($operator, [Operator::HasAny, Operator::HasPhrase, Operator::LacksPhrase], true)
                && (!is_array($operand) || !array_is_list($operand) || $operand === []
                || !array_all($operand, static fn (mixed $v): bool => is_string($v) && trim($v) !== ''))
            ) {
                $this->problem([...$at, $operator->value], "$operator->value takes a non-empty list of texts.");
            }
            if ($operator === Operator::Matches && !is_string($operand)) {
                $this->problem([...$at, $operator->value], 'matches takes a text pattern.');
            }
            if ($operator === Operator::Exists && !is_bool($operand)) {
                $this->problem([...$at, $operator->value], 'exists takes true or false.');
            }
            if (
                in_array($operator, [Operator::Within, Operator::OlderThan], true)
                && Duration::from($operand) === null
            ) {
                $this->problem([...$at, $operator->value], "$operator->value takes a duration (48h, 2d).");
            }
            $conditions[] = new Condition($one['value'], $operator, $operand);
        }

        return $conditions;
    }

    /**
     * Every reference in the step points somewhere it can: the trigger, an earlier step, the run.
     *
     * @param array<array-key, mixed> $raw
     * @param list<string> $path
     */
    private function references(array $raw, array $path, ?Trigger $trigger): void
    {
        foreach (Values::references($raw) as $reference) {
            $parts = explode('.', $reference);
            $problem = match ($parts[0]) {
                'run' => count($parts) === 2 && in_array($parts[1], ['id', 'ruleId', 'startedAt'], true)
                    ? null : 'names no run field',
                'trigger' => $this->triggerField($trigger, $parts[1] ?? ''),
                'steps' => !in_array($parts[1] ?? '', $this->earlier, true)
                    ? 'refers to a step that does not come before this one'
                    : null,
                default => 'starts with none of trigger, steps or run',
            };
            if (
                $problem === null && $parts[0] === 'trigger' && ($parts[1] ?? '') === 'inputs'
                && $trigger?->kind === TriggerKind::Manual && !in_array($parts[2] ?? '', $trigger->inputs, true)
            ) {
                $problem = 'names an input the manual trigger does not list';
            }
            if ($problem !== null) {
                $this->problem($path, "The reference {{ $reference }} $problem.");
            }
        }
    }

    private function triggerField(?Trigger $trigger, string $field): ?string
    {
        $fields = match ($trigger?->kind) {
            TriggerKind::Event => ['id', 'type', 'source', 'data', 'subject'],
            TriggerKind::Manual => ['inputs'],
            TriggerKind::Schedule => ['slot'],
            null => [],
        };
        return $trigger === null || in_array($field, ['kind', 'time', ...$fields], true)
            ? null : 'names no field on this trigger';
    }

    /**
     * The event type, or null (with the problem noted) when it is none or no service publishes it.
     *
     * @param list<string> $path
     */
    private function eventType(mixed $type, array $path): ?string
    {
        if (!is_string($type) || preg_match('/^[a-z][a-zA-Z0-9]*(\.[a-z][a-zA-Z0-9]*){2}$/', $type) !== 1) {
            return $this->problem($path, 'An event type is service.entity.action (activities.activity.imported).');
        }
        if ($this->catalog !== null && !self::published($type, $this->catalog->events())) {
            return $this->problem($path, "No service publishes $type.");
        }

        return $type;
    }

    /**
     * Whether a type is one of the published ones: a label's pattern as the broker reads it (`*`
     * one word, `#` any number of words).
     *
     * @param list<string> $patterns
     */
    public static function published(string $type, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $regex = '/^' . str_replace(['\*', '\#'], ['[^.]+', '.*'], preg_quote(trim($pattern), '/')) . '$/';
            if (preg_match($regex, $type) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $raw
     * @param list<string> $known
     * @param list<string> $path
     */
    private function unknownKeys(array $raw, array $known, array $path): void
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, $known, true)) {
                $this->problem(
                    [...$path, (string) $key],
                    "Unknown key $key here (expected: " . implode(', ', $known) . ').',
                );
            }
        }
    }

    private static function kinds(): string
    {
        return implode(', ', array_slice(self::STEP_KINDS, 0, -1)) . ' or ' . array_last(self::STEP_KINDS);
    }

    private function isName(mixed $name): bool
    {
        return is_string($name) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $name) === 1;
    }

    /** @param list<string> $path */
    private function problem(array $path, string $message): null
    {
        $this->problems[] = new RuleProblem($path, $message);

        return null;
    }
}
