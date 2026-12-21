<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\ManageReminder\Data\Request;
use App\Application\ManageReminder\Data\Result;
use App\Application\ManageReminder\ManageReminder;
use App\Domain\InvalidRule;
use App\Domain\Reminder;
use App\Domain\Reminders;
use App\Infrastructure\InMemory\InMemoryAnnouncements;
use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Symfony\Component\Yaml\Yaml;
use Turnout\Pipelines;
use Webmozart\Assert\Assert;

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
