<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Application\ListDecisions\ReadModel\DecisionPage;
use App\Application\ListDecisions\ReadModel\ListedDecisions;
use App\Application\ListRules\ReadModel\ListedRules;
use App\Application\ListRules\ReadModel\RulePage;
use App\Application\ListRuns\ReadModel\ListedRuns;
use App\Application\ListRuns\ReadModel\RunPage;
use BackedEnum;
use Closure;
use DateInterval;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use PDO;
use PDOException;
use PDOStatement;
use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Throwable;
use Turnout\Pipeline\DomainError;
use UnitEnum;

/**
 * The layers keep to themselves, checked by PHPStan (phpat; registered in phpstan.dist.neon).
 * The domain, the application and the adapters may use only what is listed for them: a package
 * or a class of PHP's that isn't listed fails, on purpose (add it here when a layer needs it).
 * The ways in (HTTP, the console, events) don't use each other, except the console's worker,
 * which runs the events' way in.
 */
final class Layers
{
    public function testTheDomainUsesOnlyItself(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Domain'))
            ->canOnly()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Domain'),
                Selector::inNamespace('Tkotosz\NoThrow'),
                Selector::inNamespace('Safe'),
                Selector::classname(BackedEnum::class),
                Selector::classname(UnitEnum::class),
                Selector::classname(RuntimeException::class),
                Selector::classname(DateTimeImmutable::class),
                Selector::classname(DateInterval::class),
                Selector::classname(DateTimeZone::class),
                // the work done inside a chain (Chain)
                Selector::classname(Closure::class),
                Selector::classname(DateMalformedStringException::class),
                // a value that can't be made (InvalidRule) is a domain error, as the pipeline knows them
                Selector::classname(DomainError::class),
            )
            ->because('the domain is what the other layers build on');
    }

    public function testTheApplicationUsesOnlyTheDomainAndThePipeline(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Application'))
            ->canOnly()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Domain'),
                Selector::inNamespace('App\Application'),
                Selector::inNamespace('Turnout\Pipeline'),
                Selector::inNamespace('Tkotosz\NoThrow'),
                Selector::inNamespace('Safe'),
                Selector::classname(RuntimeException::class),
                Selector::classname(DateTimeImmutable::class),
                // the time, from the clock the container gives, and the owner's time zone
                Selector::classname(ClockInterface::class),
                Selector::classname(DateTimeZone::class),
            )
            ->because('a use case takes a command and gives a domain result; it knows no way in, no adapter');
    }

    public function testTheAdaptersUseOnlyTheDomain(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Infrastructure'))
            ->canOnly()
            ->dependOn()
            ->classes(
                Selector::inNamespace('App\Domain'),
                Selector::inNamespace('App\Infrastructure'),
                // the read models they implement, each listed
                Selector::classname(ListedRules::class),
                Selector::classname(RulePage::class),
                Selector::classname(ListedDecisions::class),
                Selector::classname(DecisionPage::class),
                Selector::classname(ListedRuns::class),
                Selector::classname(RunPage::class),
                // the catalog's tool files, read as GraphQL; the services called over HTTP
                Selector::inNamespace('GraphQL\Language'),
                Selector::inNamespace('GraphQL\Error'),
                Selector::inNamespace('Symfony\Contracts\HttpClient'),
                Selector::classname(JsonException::class),
                Selector::classname(ClockInterface::class),
                // the database, the events it records with a change, the request's correlation id
                Selector::classname(PDO::class),
                Selector::classname(PDOException::class),
                Selector::classname(PDOStatement::class),
                Selector::inNamespace('Tkotosz\CloudEventsOutbox'),
                Selector::inNamespace('PersonalHub\Sdk\Correlation'),
                // the trace a run goes on in, and hands on to the services it calls
                Selector::inNamespace('OpenTelemetry\API\Trace'),
                Selector::inNamespace('OpenTelemetry\Context'),
                Selector::classname(Closure::class),
                Selector::inNamespace('Safe'),
                Selector::classname(RuntimeException::class),
                Selector::classname(InvalidArgumentException::class),
                Selector::classname(Throwable::class),
                Selector::classname(DateTimeImmutable::class),
                Selector::classname(DateTimeZone::class),
            )
            ->because('an adapter implements a domain interface or a read model; the container picks it');
    }

    public function testTheHttpWayInKnowsNothingOfTheOthers(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Presentation\Http'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Symfony\Component\Console'),
                Selector::inNamespace('Turnout\Console'),
                Selector::inNamespace('App\Presentation\Cli'),
                Selector::inNamespace('App\Presentation\Events'),
            )
            ->because('each way in stands on its own');
    }

    public function testTheEventsWayInKnowsNothingOfTheOthers(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Presentation\Events'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Psr\Http'),
                Selector::inNamespace('Turnout\Http'),
                Selector::inNamespace('Turnout\Console'),
                Selector::inNamespace('App\Presentation\Http'),
                Selector::inNamespace('App\Presentation\Cli'),
            )
            ->because('each way in stands on its own');
    }

    public function testTheConsoleWayInKnowsNothingOfHttp(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Presentation\Cli'))
            ->shouldNot()
            ->dependOn()
            ->classes(
                Selector::inNamespace('Psr\Http'),
                Selector::inNamespace('Turnout\Http'),
                Selector::inNamespace('App\Presentation\Http'),
            )
            ->because('each way in stands on its own');
    }
}
