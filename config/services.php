<?php

declare(strict_types=1);

use App\Application\ListDecisions\ReadModel\ListedDecisions;
use App\Application\ListRules\ReadModel\ListedRules;
use App\Application\ListRuns\ReadModel\ListedRuns;
use App\Application\Shared\Lifetime;
use App\Application\Shared\OwnerTimeZone;
use App\Domain\Announcements;
use App\Domain\Catalog;
use App\Domain\Chain;
use App\Domain\Decisions;
use App\Domain\Ids;
use App\Domain\Reminders;
use App\Domain\Rules;
use App\Domain\Runs;
use App\Domain\Scheduler;
use App\Domain\Services;
use App\Infrastructure\Catalog\FileCatalog;
use App\Infrastructure\Events\CorrelationIdExtension;
use App\Infrastructure\Events\OutboxAnnouncements;
use App\Infrastructure\Http\HttpServices;
use App\Infrastructure\Postgres\Connection;
use App\Infrastructure\Postgres\PostgresRules;
use App\Infrastructure\Postgres\PostgresRuns;
use App\Infrastructure\Postgres\SqlDecisions;
use App\Infrastructure\Postgres\SqlReminders;
use App\Infrastructure\Postgres\SqlScheduler;
use App\Infrastructure\Telemetry\TracedChain;
use App\Infrastructure\Uuid7Ids;
use App\Presentation\Cli\Cli;
use App\Presentation\Http\Api;
use App\Presentation\Http\Middleware;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use OpenTelemetry\API\Globals;
use PersonalHub\Sdk\Actor\Actor;
use PersonalHub\Sdk\Actor\ActorExtension;
use PersonalHub\Sdk\Correlation\CorrelationId;
use PersonalHub\Sdk\Logging\LogContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Tkotosz\CloudEventsOutbox\Amqp\AmqpUrl;
use Tkotosz\CloudEventsOutbox\EventRecorder;
use Tkotosz\CloudEventsOutbox\Pdo\Deduplication;
use Tkotosz\CloudEventsOutbox\Pdo\PdoOutbox;
use Tkotosz\CloudEventsOutbox\SystemClock;
use Tkotosz\CloudEventsOutbox\TraceContext;
use Tkotosz\Container\Container;
use Turnout\Application;
use Turnout\Console\Commands;
use Turnout\Environment;
use Turnout\Http\Middlewares;
use Turnout\OpenTelemetry\Spans;
use Turnout\Pipeline\Observer;
use Turnout\Trace\Keep;
use Turnout\Trace\Traces;

// What autowiring can't handle: every other class is created from its constructor. The settings
// come from environment variables (README, "The image").

// a setting the service cannot run without
$required = static fn (Container $c, string $name): string => $c->get(Environment::class)->variable($name)
    ?? throw new LogicException("$name is not set (README, \"The image\")");

return [
    // the service over HTTP, the middleware every request goes through first, its console commands
    Application::class => Api::class,
    Middlewares::class => Middleware::class,
    Commands::class => Cli::class,

    // its database and the message broker (the broker only for the worker and the migrations)
    PDO::class => static fn (Container $c): PDO => Connection::fromUrl($required($c, 'DATABASE_URL')),
    AMQPChannel::class => static fn (Container $c): AMQPChannel => AmqpUrl::channel(
        $required($c, 'MESSAGE_BROKER_URL'),
    ),

    // the rules and their runs, kept and read in PostgreSQL; ids as UUIDv7; schedules in the
    // owner's time zone (AUTOMATIONS_TIME_ZONE, Europe/Budapest by default)
    Scheduler::class => SqlScheduler::class,
    Reminders::class => SqlReminders::class,
    Decisions::class => SqlDecisions::class,
    ListedDecisions::class => SqlDecisions::class,
    Rules::class => PostgresRules::class,
    ListedRules::class => PostgresRules::class,
    Runs::class => PostgresRuns::class,
    ListedRuns::class => PostgresRuns::class,
    Ids::class => Uuid7Ids::class,
    ClockInterface::class => SystemClock::class,
    Lifetime::class => static fn (Container $c): Lifetime => new Lifetime(
        max(1, min(365, (int)($c->get(Environment::class)->variable('AUTOMATIONS_RUN_DAYS') ?? '7'))),
    ),
    OwnerTimeZone::class => static fn (Container $c): OwnerTimeZone => new OwnerTimeZone(new DateTimeZone(
        $c->get(Environment::class)->variable('AUTOMATIONS_TIME_ZONE') ?? 'Europe/Budapest',
    )),

    // what rules can use: the platform's collection of the services' tool files and labels
    // (personal-hub's var/catalog/, mounted at AUTOMATIONS_CATALOG, /catalog by default), and the
    // services called on the platform's network as the owner (OWNER_TOKEN, from personal-hub's
    // bin/add-service --acts-for-owner)
    FileCatalog::class => static fn (Container $c): FileCatalog => new FileCatalog(
        $c->get(Environment::class)->variable('AUTOMATIONS_CATALOG') ?? '/catalog',
    ),
    Catalog::class => FileCatalog::class,
    Services::class => static fn (Container $c): Services => new HttpServices(
        HttpClient::create(),
        $c->get(FileCatalog::class),
        $required($c, 'OWNER_TOKEN'),
    ),

    // a run goes on in the trace of what started it, whichever round of the worker takes it up
    Chain::class => static fn (): Chain => new TracedChain(Globals::tracerProvider()->getTracer('automations')),

    // notifications for the owner and runs finished, recorded in the outbox
    Announcements::class => OutboxAnnouncements::class,

    // events: recorded in the outbox table in the change's transaction, with the trace and the
    // request's correlation id; handled once per event (Deduplication)
    EventRecorder::class => static fn (Container $c): EventRecorder => new EventRecorder(
        new PdoOutbox($c->get(PDO::class)),
        'automations',
        [new TraceContext(), $c->get(CorrelationIdExtension::class), $c->get(ActorExtension::class)],
    ),
    // who does what is being done (personal-hub contract/events.md): the request's client, or
    // the automations themselves outside a request
    Actor::class => static fn (): Actor => new Actor('automations'),
    Deduplication::class => static fn (Container $c): Deduplication => new Deduplication($c->get(PDO::class)),

    // log lines: JSON on the error output, with service, level, correlationId and traceId
    // (personal-hub contract); LOG_LEVEL sets the lowest level written (info by default). The
    // kernel logs a step that threw with this logger (Turnout's LogFailures): its run's id
    // (`runId`, the name of the run's file in var/traces) is copied beside traceId, under "extra"
    CorrelationId::class => static fn (): CorrelationId => new CorrelationId(),
    LoggerInterface::class => static fn (Container $c): LoggerInterface => new Logger(
        'automations',
        [new StreamHandler('php://stderr', match ($c->get(Environment::class)->variable('LOG_LEVEL')) {
            'debug' => Level::Debug,
            'notice' => Level::Notice,
            'warning' => Level::Warning,
            'error' => Level::Error,
            default => Level::Info,
        })->setFormatter(new JsonFormatter())],
        [
            new LogContext($c->get(CorrelationId::class), 'automations'),
            static fn (LogRecord $record): LogRecord => is_string($record->context['runId'] ?? null)
                ? $record->with(extra: [...$record->extra, 'runId' => $record->context['runId']])
                : $record,
        ],
    ),

    // the runs where something broke (a step threw), kept to replay (README "Failed runs"):
    // without values (they may hold personal data), at most 200 a pipeline, the oldest removed
    // first, in var/traces (a volume where it runs). The tests keep none (TestContainer).
    Traces::class => static fn (): Traces => new Traces(
        dirname(__DIR__) . '/var/traces',
        Keep::Failures,
        values: false,
        most: 200,
        root: dirname(__DIR__),
    ),

    // a span for every run and each of its stages (tkotosz/turnout-opentelemetry), from the
    // tracer provider OpenTelemetry's autoloading set up (the OTEL_* settings): a run's span
    // is a child of the span current when it starts (the request's, an event's consumer span)
    Observer::class => static fn (): Observer => new Spans(Globals::tracerProvider()->getTracer('turnout')),
];
