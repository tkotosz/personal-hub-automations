<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\AdvanceRuns\AdvanceRuns;
use App\Application\AdvanceRuns\Data\AdvanceRound;
use App\Application\SaveRule\Data\RuleInput;
use App\Application\SaveRule\SaveRule;
use App\Application\StartScheduled\Data\ScheduleRound;
use App\Application\StartScheduled\StartScheduled;
use App\Application\SwitchRule\Data\RuleSwitch;
use App\Application\SwitchRule\SwitchRule;
use App\Application\TakeEvent\Data\EventArrived;
use App\Application\TakeEvent\TakeEvent;
use App\Domain\CallAnswer;
use App\Domain\Notification;
use App\Domain\Rule;
use App\Domain\Run;
use App\Domain\StepRecord;
use App\Infrastructure\InMemory\InMemoryAnnouncements;
use App\Infrastructure\InMemory\InMemoryRules;
use App\Infrastructure\InMemory\InMemoryRuns;
use App\Tests\Doubles\SettableClock;
use App\Tests\Doubles\StandInCatalog;
use App\Tests\Doubles\StandInServices;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;
use Safe\DateTimeImmutable;
use Symfony\Component\Yaml\Yaml;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipelines;
use Webmozart\Assert\Assert;

use function Safe\file_get_contents;

/**
 * Steps every feature uses: the catalog and the services as a scenario sets them, rules written
 * before the scenario's use case, time passing (each worker round: events taken, scheduled rules
 * started, runs taken as far as they go), and what came of it: calls, notifications, runs.
 * Documents are written as YAML, as the owner edits them.
 */
final class AutomationsContext implements Context
{
    private string $lastEvent = '';

    public function __construct(
        private readonly Pipelines $pipelines,
        private readonly StandInCatalog $catalog,
        private readonly StandInServices $services,
        private readonly SettableClock $clock,
        private readonly InMemoryRules $rules,
        private readonly InMemoryRuns $runs,
        private readonly InMemoryAnnouncements $announcements,
        private readonly LastResult $lastResult,
    ) {
    }

    #[Given('the services offer :tool')]
    public function theServicesOffer(string $tool): void
    {
        $this->catalog->offer($tool);
    }

    #[Given('the services offer :tool with the inputs :inputs')]
    public function theServicesOfferWithTheInputs(string $tool, string $inputs): void
    {
        $this->catalog->offer($tool, self::inputs($inputs));
    }

    #[Given('the services offer the writing tool :tool with the inputs :inputs')]
    public function theServicesOfferTheWritingTool(string $tool, string $inputs): void
    {
        $this->catalog->offer($tool, self::inputs($inputs), 'writes');
    }

    #[Given('the services offer the destructive tool :tool with the inputs :inputs')]
    public function theServicesOfferTheDestructiveTool(string $tool, string $inputs): void
    {
        $this->catalog->offer($tool, self::inputs($inputs), 'destructive');
    }

    #[Given('the services publish :patterns')]
    public function theServicesPublish(string $patterns): void
    {
        $this->catalog->events = array_map(trim(...), explode(',', $patterns));
    }

    #[Given('the services no longer offer :tool')]
    public function theServicesNoLongerOffer(string $tool): void
    {
        $this->catalog->withdraw($tool);
    }

    #[Given('it is :time')]
    public function itIs(string $time): void
    {
        $this->clock->set(new DateTimeImmutable($time));
    }

    #[Given('the owner has the rule :name:')]
    public function theOwnerHasTheRule(string $name, PyStringNode $document): void
    {
        $rule = $this->pipelines->run(
            SaveRule::class,
            new RuleInput(null, $name, Yaml::parse($document->getRaw()), null),
        );
        Assert::isInstanceOf($rule, Rule::class, 'the rule is kept: ' . print_r($rule, true));
    }

    #[Given('the owner has the rule :name, not notifying failures:')]
    public function theOwnerHasTheRuleNotNotifying(string $name, PyStringNode $document): void
    {
        $rule = $this->pipelines->run(
            SaveRule::class,
            new RuleInput(null, $name, Yaml::parse($document->getRaw()), false),
        );
        Assert::isInstanceOf($rule, Rule::class);
    }

    #[Given('the owner has the story highlight rule')]
    public function theOwnerHasTheStoryHighlightRule(): void
    {
        $this->theOwnerHasTheRule('Story highlight', new PyStringNode(
            explode("\n", file_get_contents(dirname(__DIR__, 2) . '/docs/story-highlight.yaml')),
            0,
        ));
    }

    #[Given('the rule :name is off')]
    public function theRuleIsOff(string $name): void
    {
        $switched = $this->pipelines->run(SwitchRule::class, new RuleSwitch($this->rule($name)->id, false));
        Assert::isInstanceOf($switched, Rule::class);
    }

    #[Given('the tool :tool answers:')]
    public function theToolAnswers(string $tool, PyStringNode $data): void
    {
        $this->services->answer($tool, new CallAnswer(self::map(Yaml::parse($data->getRaw())), []));
    }

    #[Given('the tool :tool answers the userError :code')]
    public function theToolAnswersTheUserError(string $tool, string $code): void
    {
        $this->services->answer($tool, new CallAnswer([], [['code' => $code, 'message' => 'refused']]));
    }

    #[Given('the tool :tool answers the userError :code once')]
    public function theToolAnswersTheUserErrorOnce(string $tool, string $code): void
    {
        $this->services->answer($tool, new CallAnswer([], [['code' => $code, 'message' => 'refused']]), false);
    }

    #[Given('the tool :tool cannot be run')]
    public function theToolCannotBeRun(string $tool): void
    {
        $this->services->answer($tool, new RuntimeException(explode('_', $tool)[0] . ' could not be reached'));
    }

    #[Given('the tool :tool cannot be run once')]
    public function theToolCannotBeRunOnce(string $tool): void
    {
        $this->services->answer($tool, new RuntimeException(explode('_', $tool)[0] . ' could not be reached'), false);
    }

    #[When('the event :type arrives with:')]
    #[Given('the event :type arrived with:')]
    public function theEventArrivesWith(string $type, PyStringNode $data): void
    {
        $this->lastEvent = 'event-' . bin2hex(random_bytes(6));
        $this->arrives($type, $this->lastEvent, self::map(Yaml::parse($data->getRaw())));
    }

    #[When('the event :type arrives again')]
    public function theEventArrivesAgain(string $type): void
    {
        $this->arrives($type, $this->lastEvent, []);
    }

    #[When(':minutes minutes pass')]
    #[Given(':minutes minutes passed')]
    public function minutesPass(int $minutes): void
    {
        for ($minute = 0; $minute < $minutes; ++$minute) {
            $this->clock->later('PT1M');
            $this->round();
        }
    }

    #[When(':hours hours pass')]
    #[Given(':hours hours passed')]
    public function hoursPass(int $hours): void
    {
        $this->clock->later("PT{$hours}H");
        $this->round();
    }

    #[When(':days days pass')]
    #[Given(':days days passed')]
    public function daysPass(int $days): void
    {
        $this->clock->later("P{$days}D");
        $this->round();
    }

    #[When('the worker takes up the runs')]
    public function theWorkerTakesUpTheRuns(): void
    {
        $this->round();
    }

    #[Then(':tool was called with:')]
    public function wasCalledWith(string $tool, PyStringNode $inputs): void
    {
        $calls = $this->services->callsOf($tool);
        Assert::notEmpty($calls, "$tool was called");
        Assert::eq($calls[array_key_last($calls)], Yaml::parse($inputs->getRaw()));
    }

    #[Then(':tool was called :times times')]
    public function wasCalledTimes(string $tool, int $times): void
    {
        Assert::count($this->services->callsOf($tool), $times);
    }

    #[Then(':tool was not called')]
    public function wasNotCalled(string $tool): void
    {
        Assert::isEmpty($this->services->callsOf($tool));
    }

    #[Then('the owner is notified :title')]
    public function theOwnerIsNotified(string $title): void
    {
        Assert::inArray($title, $this->titles());
    }

    #[Then('the owner is notified :title: :text')]
    public function theOwnerIsNotifiedWithText(string $title, string $text): void
    {
        $found = array_filter(
            $this->announcements->notifications,
            static fn (Notification $n): bool => $n->title === $title,
        );
        Assert::notEmpty($found, "the owner was notified $title");
        Assert::same(array_values($found)[0]->text, $text);
    }

    #[Then('the notification :title links to :link')]
    public function theNotificationLinksTo(string $title, string $link): void
    {
        $found = array_values(array_filter(
            $this->announcements->notifications,
            static fn (Notification $n): bool => $n->title === $title,
        ));
        Assert::notEmpty($found);
        Assert::same($found[0]->link, $link);
    }

    #[Then('the notification :title links to its run')]
    public function theNotificationLinksToItsRun(string $title): void
    {
        $this->theNotificationLinksTo($title, '/automations?run=' . $this->lastRun()->id);
    }

    #[Then('the owner is not notified')]
    public function theOwnerIsNotNotified(): void
    {
        Assert::same($this->titles(), []);
    }

    #[Then('the owner is notified only once')]
    public function theOwnerIsNotifiedOnce(): void
    {
        Assert::count($this->announcements->notifications, 1);
    }

    #[Then('the rule :name ran :count times')]
    #[Then('the rule :name ran :count time')]
    public function theRuleRan(string $name, int $count): void
    {
        Assert::same($this->runs->page($this->rule($name)->id, null, 100, 0)->totalCount, $count);
    }

    #[Then('the run succeeded')]
    public function theRunSucceeded(): void
    {
        $this->theRunIs('succeeded');
    }

    #[Then('the run is :status')]
    public function theRunIs(string $status): void
    {
        $run = $this->lastRun();
        Assert::same(
            strtolower(str_replace('_', ' ', $run->status->value)),
            strtolower($status),
            'run: ' . print_r($run, true),
        );
    }

    #[Then('the run failed: :error')]
    public function theRunFailed(string $error): void
    {
        $run = $this->lastRun();
        Assert::same($run->status->value, 'FAILED');
        Assert::same($run->error, $error);
    }

    #[Then('the run ended: :error')]
    public function theRunEnded(string $error): void
    {
        Assert::same($this->lastRun()->error, $error);
    }

    #[Then('the end of the run was announced')]
    public function theEndWasAnnounced(): void
    {
        $run = $this->lastRun();
        Assert::same($this->announcements->finished, ["$run->id {$run->status->value}"]);
    }

    #[Then('the end of the run was not announced')]
    public function theEndWasNotAnnounced(): void
    {
        Assert::same($this->announcements->finished, []);
    }

    #[Then('the step :step is :status')]
    public function theStepIs(string $step, string $status): void
    {
        $record = $this->lastRun()->record($step);
        Assert::notNull($record, "the step $step was started");
        Assert::same(strtolower($record->status->value), strtolower($status), 'step: ' . ($record->error ?? ''));
    }

    #[Then('the step :step was tried :count times')]
    public function theStepWasTried(string $step, int $count): void
    {
        $record = $this->lastRun()->record($step);
        Assert::isInstanceOf($record, StepRecord::class);
        Assert::same($record->attempts, $count);
    }

    #[Then('the rule :name is paused')]
    public function theRuleIsPaused(string $name): void
    {
        $rule = $this->rule($name);
        Assert::false($rule->enabled);
        Assert::notNull($rule->pausedReason);
    }

    public function rule(string $name): Rule
    {
        foreach ($this->rules->page(100, 0)->rules as $rule) {
            if ($rule->name === $name) {
                return $rule;
            }
        }
        throw new RuntimeException("No rule $name");
    }

    public function lastRun(): Run
    {
        $run = $this->runs->page(null, null, 1, 0)->runs[0] ?? null;
        Assert::notNull($run, 'a run started');

        return $run;
    }

    /** @param array<string, mixed> $data */
    private function arrives(string $type, string $id, array $data): void
    {
        $this->lastResult->value = $taken = $this->pipelines->run(TakeEvent::class, new EventArrived(
            $id,
            $type,
            explode('.', $type)[0],
            is_string($data['id'] ?? null) ? $data['id'] : null,
            $this->clock->now()->format('Y-m-d\TH:i:s.v\Z'),
            $data,
        ));
        if ($taken instanceof BrokenPipe) {
            throw $taken->exception;
        }
        $this->round();
    }

    /** A round of the worker: the scheduled rules due started, the runs with something to do taken up. */
    private function round(): void
    {
        foreach (
            [
            $this->pipelines->run(StartScheduled::class, new ScheduleRound()),
            $this->pipelines->run(AdvanceRuns::class, new AdvanceRound(100)),
            ] as $result
        ) {
            if ($result instanceof BrokenPipe) {
                throw $result->exception;
            }
        }
    }

    /** @return list<string> */
    private function titles(): array
    {
        return array_map(static fn (Notification $n): string => $n->title, $this->announcements->notifications);
    }

    /** @return list<string> */
    private static function inputs(string $inputs): array
    {
        return array_map(trim(...), explode(',', $inputs));
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        $map = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
