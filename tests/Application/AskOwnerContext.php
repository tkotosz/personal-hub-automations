<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\AnswerDecision\AnswerDecision;
use App\Application\AnswerDecision\Data\Answer;
use App\Application\AskQuestion\AskQuestion;
use App\Application\AskQuestion\Data\AgentQuestion;
use App\Application\ListDecisions\Data\DecisionsQuery;
use App\Application\ListDecisions\ListDecisions;
use App\Application\ListDecisions\ReadModel\DecisionPage;
use App\Application\WithdrawDecision\Data\DecisionToWithdraw;
use App\Application\WithdrawDecision\WithdrawDecision;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use App\Domain\DecisionStatus;
use App\Domain\InvalidRule;
use App\Infrastructure\InMemory\InMemoryAnnouncements;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\Then;
use Behat\Step\When;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Turnout\Pipelines;
use Webmozart\Assert\Assert;

/** Questions asked by rules and agents, the owner's answers, and what came of them. */
final class AskOwnerContext implements Context
{
    public function __construct(
        private readonly Pipelines $pipelines,
        private readonly InMemoryAnnouncements $announcements,
        private readonly LastResult $lastResult,
    ) {
    }

    #[When('the agent :agent asks:')]
    public function theAgentAsks(string $agent, PyStringNode $question): void
    {
        $this->lastResult->value = $this->pipelines->run(
            AskQuestion::class,
            new AgentQuestion(Yaml::parse($question->getRaw()), $agent),
        );
    }

    #[When('the owner answers :label')]
    #[When('the owner answers :label again')]
    public function theOwnerAnswers(string $label): void
    {
        $this->answer($label);
    }

    #[When('the owner answers :label, adding :comment')]
    public function theOwnerAnswersAdding(string $label, string $comment): void
    {
        $this->answer($label, comment: $comment);
    }

    #[When('an agent answers :label')]
    public function anAgentAnswers(string $label): void
    {
        $this->answer($label, byOwner: false);
    }

    #[When('the owner answers :label by its button')]
    public function theOwnerAnswersByItsButton(string $label): void
    {
        $this->answer($label, key: $this->last()->buttonKey);
    }

    #[When('the owner answers :label by a link with another key')]
    public function theOwnerAnswersByALinkWithAnotherKey(string $label): void
    {
        $this->answer($label, key: 'another');
    }

    #[When('the agent :agent withdraws it')]
    public function theAgentWithdrawsIt(string $agent): void
    {
        $this->lastResult->value = $this->pipelines->run(
            WithdrawDecision::class,
            new DecisionToWithdraw($this->last()->id, $agent),
        );
    }

    #[Then('the owner is asked :question')]
    public function theOwnerIsAsked(string $question): void
    {
        $decision = $this->last();
        Assert::same($decision->question, $question);
        Assert::same($decision->status, DecisionStatus::Open);
    }

    #[Then('the choice :label shows that :tool is given:')]
    public function theChoiceShows(string $label, string $tool, PyStringNode $inputs): void
    {
        $actions = $this->last()->actions($this->index($label));
        Assert::count($actions, 1);
        Assert::same($actions[0]['tool'], $tool);
        Assert::eq($actions[0]['details'], Yaml::parse($inputs->getRaw()));
    }

    #[Then('the question is answered with :label')]
    public function theQuestionIsAnsweredWith(string $label): void
    {
        $decision = $this->last();
        Assert::same($decision->status, DecisionStatus::Answered);
        Assert::same($decision->choice, $this->index($label));
        Assert::null($decision->error);
    }

    #[Then('the owner added :comment')]
    public function theOwnerAdded(string $comment): void
    {
        Assert::same($this->last()->comment, $comment);
    }

    #[Then('the question is open again: :error')]
    public function theQuestionIsOpenAgain(string $error): void
    {
        $decision = $this->last();
        Assert::same($decision->status, DecisionStatus::Open);
        Assert::same($decision->error, $error);
    }

    #[Then('the question :question is :status')]
    public function theQuestionIs(string $question, string $status): void
    {
        $found = array_values(array_filter($this->all(), static fn (Decision $d): bool => $d->question === $question));
        Assert::count($found, 1);
        Assert::same(strtolower($found[0]->status->value), $status);
    }

    #[Then('the answer is refused: :why')]
    public function theAnswerIsRefused(string $why): void
    {
        Assert::isInstanceOf($this->lastResult->value, DecisionRefused::class);
        Assert::same($this->lastResult->value->message, $why);
    }

    #[Then('the question is refused: :problem')]
    public function theQuestionIsRefused(string $problem): void
    {
        Assert::isInstanceOf($this->lastResult->value, InvalidRule::class);
        Assert::same($this->lastResult->value->problems[0]->message, $problem);
        Assert::isEmpty($this->all());
    }

    #[Then('the notification has the buttons :labels')]
    public function theNotificationHasTheButtons(string $labels): void
    {
        $buttons = $this->announcements->notifications[0]->actions ?? [];
        Assert::same(implode(', ', array_column($buttons, 'title')), $labels);
    }

    #[Then('the notification has no buttons')]
    public function theNotificationHasNoButtons(): void
    {
        $this->theNotificationHasTheButtons('');
    }

    #[Then('its notification is withdrawn')]
    public function itsNotificationIsWithdrawn(): void
    {
        Assert::count($this->announcements->withdrawals, 1);
        Assert::same($this->announcements->withdrawals[0]->group, $this->announcements->notifications[0]->group);
    }

    #[Then('its notification is not withdrawn')]
    public function itsNotificationIsNotWithdrawn(): void
    {
        Assert::isEmpty($this->announcements->withdrawals);
    }

    private function answer(string $label, ?string $comment = null, bool $byOwner = true, ?string $key = null): void
    {
        $this->lastResult->value = $this->pipelines->run(AnswerDecision::class, new Answer(
            $this->last()->id,
            $this->index($label),
            $comment,
            $byOwner,
            $key !== null,
            $key,
        ));
    }

    private function index(string $label): int
    {
        foreach ($this->last()->choices as $index => $choice) {
            if ($choice->label === $label) {
                return $index;
            }
        }

        throw new RuntimeException("The question has no choice $label");
    }

    private function last(): Decision
    {
        $all = $this->all();
        Assert::notEmpty($all, 'the owner was asked something');

        return $all[0];
    }

    /** @return list<Decision> */
    private function all(): array
    {
        $page = $this->pipelines->run(ListDecisions::class, new DecisionsQuery(null, null, 100, 0));
        Assert::isInstanceOf($page, DecisionPage::class);

        return $page->decisions;
    }
}
