<?php

declare(strict_types=1);

namespace App\Presentation\Cli\Worker;

use AMQPChannel;
use App\Application\AdvanceRuns\AdvanceRuns;
use App\Application\AdvanceRuns\Data\AdvanceRound;
use App\Application\PurgeRuns\Data\PurgeRound;
use App\Application\PurgeRuns\PurgeRuns;
use App\Application\StartScheduled\Data\ScheduleRound;
use App\Application\StartScheduled\StartScheduled;
use App\Presentation\Events\HandleEvent;
use App\Presentation\Events\Subscriptions;
use Generator;
use PDO;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpConsumer;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpPublisher;
use Tkotosz\CloudEventsOutbox\Pdo\OutboxRelay;
use Turnout\Console\Outcome;
use Turnout\Console\Tone;
use Turnout\Pipeline\Ask;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Effects;
use Turnout\Pipeline\Stop;
use Turnout\Pipelines;

/**
 * The worker's rounds, until asked to stop: once a minute the scheduled rules due started, once a
 * day the old runs purged; then the events waiting on the queue taken (rules started, waits
 * ended), the runs with something to do taken as far as they go (their calls, notifications), and
 * the outbox sent to the broker. A round that fails is logged and the next one tries again. After
 * each round it reports, so a stop (Ctrl+C, SIGTERM from `docker stop`) ends it between rounds.
 */
final readonly class Work
{
    /** runs taken up in one round at most, so a stop never waits long */
    private const int RUNS_A_ROUND = 20;

    public function __construct(
        private PDO $pdo,
        private AMQPChannel $channel,
        private HandleEvent $handle,
        private Pipelines $pipelines,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** @return Generator<int, Round, mixed, Outcome> */
    #[Effects]
    public function __invoke(WorkerInput $input): Generator
    {
        $relay = new OutboxRelay($this->pdo, new AmqpPublisher($this->channel));
        $consumer = new AmqpConsumer($this->channel, Subscriptions::QUEUE, Subscriptions::PATTERNS);
        $failed = new FailedRounds();
        $minute = '';
        $day = '';
        for ($round = 1;; ++$round) {
            $now = $this->clock->now();
            if ($now->format('Y-m-d H:i') !== $minute) {
                $minute = $now->format('Y-m-d H:i');
                $this->scheduled($now->format('Y-m-d') !== $day);
                $day = $now->format('Y-m-d');
            }
            $result = $this->round($relay, $consumer);
            if ($result === null && $failed->oneMore()) {
                $this->logger->error('Worker rounds failed in a row: stopping, to start again with new connections', [
                    'rounds' => $failed->inARow(),
                ]);

                return Outcome::failure(
                    "{$failed->inARow()} rounds failed in a row: stopping, so the container starts again with new"
                    . ' connections',
                );
            }
            if ($result !== null) {
                $failed->none();
            }
            [$sent, $handled] = $result ?? [0, 0];
            if ($input->once || (yield from Ask::for(new Round($round, $sent, $handled))) instanceof Stop) {
                return Outcome::text()->with(Tone::Note, "Stopped after $round rounds");
            }
            if ($sent === 0 && $handled === 0) {
                sleep($input->pause);
            }
        }
    }

    /** The scheduled jobs: the scheduled rules (every minute), the purge (once a day, and at the start). */
    private function scheduled(bool $newDay): void
    {
        $started = $this->pipelines->run(StartScheduled::class, new ScheduleRound());
        if ($started instanceof BrokenPipe) {
            $this->logger->error(
                'Starting scheduled rules failed: {message}',
                ['message' => $started->exception->getMessage()],
            );
        } elseif ($started->count > 0) {
            $this->logger->info('Scheduled rules started', ['count' => $started->count]);
        }
        if ($newDay) {
            $purged = $this->pipelines->run(PurgeRuns::class, new PurgeRound());
            if ($purged instanceof BrokenPipe) {
                $this->logger->error('Purging failed: {message}', ['message' => $purged->exception->getMessage()]);
            } else {
                $this->logger->info('Purged old runs', ['count' => $purged->count]);
            }
        }
    }

    /**
     * @return array{int, int}|null how many events it sent, and events and runs it handled; null when the
     *     round failed
     */
    private function round(OutboxRelay $relay, AmqpConsumer $consumer): ?array
    {
        try {
            $handled = $consumer->receive($this->handle, 100);
            $advanced = $this->pipelines->run(AdvanceRuns::class, new AdvanceRound(self::RUNS_A_ROUND));
            if ($advanced instanceof BrokenPipe) {
                throw $advanced->exception;
            }
            foreach ($advanced->broken as $broken) {
                $this->logger->error('A run could not be taken up: {message}', ['message' => $broken]);
            }
            $sent = $relay->relay(100);
        } catch (Throwable $exception) {
            $this->logger->error(
                'A worker round failed: {message}',
                ['message' => $exception->getMessage(), 'exception' => $exception],
            );

            return null;
        }
        if ($sent > 0 || $handled > 0 || $advanced->count > 0) {
            $this->logger->info('Worker round', ['sent' => $sent, 'handled' => $handled, 'runs' => $advanced->count]);
        }

        return [$sent, $handled + $advanced->count];
    }
}
