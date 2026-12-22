<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\ManageReminder\Data\Request;
use App\Application\ManageReminder\Data\Result;
use App\Application\ManageReminder\ManageReminder;
use App\Domain\InvalidRule;
use App\Domain\Notification;
use App\Domain\Reminder;
use App\Domain\Reminders;
use App\Domain\Withdrawal;
use App\Infrastructure\InMemory\InMemoryAnnouncements;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;
use Turnout\Pipelines;
use Webmozart\Assert\Assert;

use function Safe\parse_url;
use function Safe\strtotime;

final class ManageReminderContext implements Context
{
    private string $previous;

    public function __construct(
        private readonly Pipelines $pipelines,
        private readonly Reminders $store,
        private readonly InMemoryAnnouncements $events
    ) {
    }

    private function current(): Reminder
    {
        $items = iterator_to_array($this->store->all(), false);
        Assert::count($items, 1);
        return $items[0];
    }

    private function execute(Request $request): Result
    {
        $result = $this->pipelines->run(ManageReminder::class, $request);
        Assert::isInstanceOf($result, Result::class, print_r($result, true));
        return $result;
    }

    #[Given('the reminder is:')]
    public function create(PyStringNode $spec): void
    {
        $this->execute(new Request('save', ['definition' => Yaml::parse($spec->getRaw())]));
    }

    #[Then('its next alert is :time')]
    public function next(string $time): void
    {
        Assert::same($this->current()->view()['nextAlert'], $time);
    }

    #[Then('it has alerted :count times')]
    public function alerted(int $count): void
    {
        Assert::count($this->events->notifications, $count);
    }

    #[Then('it has no alert planned')]
    public function noAlertPlanned(): void
    {
        Assert::null($this->current()->view()['nextAlert']);
    }

    #[Then('it has no next alert')]
    public function quiet(): void
    {
        Assert::null($this->current()->next);
    }

    #[When('I finish this occurrence')]
    public function done(): void
    {
        $r = $this->current();
        $this->previous = $r->occurrence();
        $this->execute(new Request('done', ['id' => $r->id, 'occurrence' => $this->previous]));
    }

    #[Then('finishing the earlier occurrence is refused')]
    public function stale(): void
    {
        $request = new Request('done', ['id' => $this->current()->id, 'occurrence' => $this->previous]);
        Assert::isInstanceOf($this->pipelines->run(ManageReminder::class, $request), InvalidRule::class);
    }

    #[When('I snooze it until :until')]
    public function snooze(string $until): void
    {
        $r = $this->current();
        $this->execute(new Request('snooze', ['id' => $r->id, 'occurrence' => $r->occurrence(), 'until' => $until]));
    }

    #[Then('the last reminder requests :channel')]
    public function channel(string $channel): void
    {
        $events = $this->events->notifications;
        Assert::notEmpty($events);
        Assert::same($events[array_key_last($events)]->channels, $channel);
    }

    private function last(): Notification
    {
        $events = $this->events->notifications;
        Assert::notEmpty($events);
        return $events[array_key_last($events)];
    }

    /** @return array{title:string,link:string} */
    private function button(string $title): array
    {
        foreach ($this->last()->actions as $action) {
            if ($action['title'] === $title) {
                return $action;
            }
        }
        throw new InvalidArgumentException("The last reminder has no $title button.");
    }

    #[Then('the last reminder replaces the earlier alerts of the same reminder')]
    public function grouped(): void
    {
        Assert::same($this->last()->group, 'reminder:' . $this->current()->id);
    }

    #[Then('the last reminder is sticky')]
    public function sticky(): void
    {
        Assert::true($this->last()->sticky);
    }

    #[Then('the last reminder is not sticky')]
    public function notSticky(): void
    {
        Assert::false($this->last()->sticky);
    }

    #[Then('the last reminder is silent')]
    public function silent(): void
    {
        Assert::true($this->last()->silent);
    }

    #[Then('the last reminder is not silent')]
    public function notSilent(): void
    {
        Assert::false($this->last()->silent);
    }

    #[Then('the last reminder expires at :time')]
    public function expires(string $time): void
    {
        Assert::same(gmdate('Y-m-d\TH:i:s\Z', strtotime((string) $this->last()->expiresAt)), $time);
    }

    #[Then('the last reminder opens the reminder\'s own page')]
    public function opensOwnPage(): void
    {
        Assert::same($this->last()->link, '/automations/reminders/' . $this->current()->id);
    }

    #[Then('the last reminder opens :link')]
    public function opens(string $link): void
    {
        Assert::same($this->last()->link, $link);
    }

    #[Then('the last reminder has the buttons :first and :second')]
    public function buttons(string $first, string $second): void
    {
        Assert::same(array_column($this->last()->actions, 'title'), [$first, $second]);
    }

    #[Then('the :title button snoozes for :duration')]
    public function snoozeButton(string $title, string $duration): void
    {
        Assert::endsWith($this->button($title)['link'], '&for=' . $duration);
    }

    #[When('I press Done on the last reminder')]
    public function pressDone(): void
    {
        $query = [];
        parse_str((string) parse_url($this->button('Done')['link'], PHP_URL_QUERY), $query);
        $this->execute(new Request('done', [
            'id' => $this->current()->id,
            'occurrence' => is_string($query['occurrence'] ?? null) ? $query['occurrence'] : '',
        ]));
    }

    #[When('I press Done on the last reminder in the notification')]
    public function pressDoneInNotification(): void
    {
        $query = [];
        parse_str((string) parse_url($this->button('Done')['link'], PHP_URL_QUERY), $query);
        $this->execute(new Request('done', [
            'id' => $this->current()->id,
            'occurrence' => is_string($query['occurrence'] ?? null) ? $query['occurrence'] : '',
            'fromNotification' => true,
        ]));
    }

    #[When('I cancel it')]
    public function cancel(): void
    {
        $r = $this->current();
        $this->execute(new Request('cancel', ['id' => $r->id, 'occurrence' => $r->occurrence()]));
    }

    private function lastWithdrawal(): Withdrawal
    {
        $withdrawals = $this->events->withdrawals;
        Assert::notEmpty($withdrawals);
        return $withdrawals[array_key_last($withdrawals)];
    }

    #[Then('the alert is withdrawn as :title')]
    public function withdrawn(string $title): void
    {
        $withdrawal = $this->lastWithdrawal();
        Assert::same($withdrawal->title, $title);
        Assert::same($withdrawal->group, 'reminder:' . $this->current()->id);
    }

    #[Then('the withdrawal says :text')]
    public function withdrawalSays(string $text): void
    {
        Assert::same($this->lastWithdrawal()->text, $text);
    }

    #[Then('the withdrawal says nothing more')]
    public function withdrawalSaysNothing(): void
    {
        Assert::null($this->lastWithdrawal()->text);
    }

    #[Then('nothing is withdrawn')]
    public function nothingWithdrawn(): void
    {
        Assert::same($this->events->withdrawals, []);
    }

    #[Then(':count alerts have been withdrawn')]
    public function withdrawals(int $count): void
    {
        Assert::count($this->events->withdrawals, $count);
    }

    #[Then('the reminder is finished')]
    public function finished(): void
    {
        Assert::same($this->current()->status, 'DONE');
    }

    #[Then('the reminder is still open')]
    public function stillOpen(): void
    {
        Assert::same($this->current()->status, 'OPEN');
    }

    #[Then('it now waits for :day')]
    public function waitsFor(string $day): void
    {
        Assert::same($this->current()->day, $day);
    }

    #[When('I let it close by itself')]
    public function letItClose(): void
    {
        $r = $this->current();
        $this->execute(new Request('save', [
            'id' => $r->id,
            'occurrence' => $r->occurrence(),
            'definition' => ['closesItself' => true] + $r->spec->raw,
        ]));
    }

    #[When('I change only its snooze to :duration')]
    public function changeSnooze(string $duration): void
    {
        $r = $this->current();
        $this->execute(new Request('save', [
            'id' => $r->id,
            'occurrence' => $r->occurrence(),
            'definition' => ['snooze' => $duration] + $r->spec->raw,
        ]));
    }

    #[Then('the agenda for March has :count entries')]
    public function agenda(int $count): void
    {
        $page = $this->execute(new Request('agenda', ['from' => '2027-03-01', 'to' => '2027-03-31']));
        Assert::count($page->items, $count);
    }

    #[When('inventory sends revision :revision due :date')]
    public function inventory(int $revision, string $date): void
    {
        $this->execute($this->warranty($revision, $date));
    }

    private function warranty(int $revision, string $date, bool $new = false): Request
    {
        return new Request('save', ['key' => 'warranty', 'sourceRevision' => $revision, 'newOccurrence' => $new,
            'definition' => ['title' => 'Warranty', 'date' => $date]], 'inventory');
    }

    #[Then('the previous inventory version is refused')]
    public function staleUpdate(): void
    {
        $result = $this->pipelines->run(ManageReminder::class, $this->warranty(1, '2027-03-10'));
        Assert::isInstanceOf($result, InvalidRule::class);
    }

    #[When('inventory explicitly starts another warranty')]
    public function renew(): void
    {
        $this->execute($this->warranty(3, '2027-03-20', true));
    }

    #[When('inventory withdraws the warranty')]
    public function withdraw(): void
    {
        $this->execute(new Request('withdraw', ['key' => 'warranty', 'sourceRevision' => 4], 'inventory'));
    }
}
