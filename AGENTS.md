# automations: a personal-hub app built with Turnout

See `README.md` for how it is laid out, run and checked. It meets personal-hub's service contract
(its `docs/architecture.md`, section 7, and `contract/`); `make contract-verify` in
personal-hub checks it. Everything runs in containers (`make test`, `make lint`), and needs only
Docker. The image has the PHP extensions the service needs (amqp, pdo_pgsql, opentelemetry).

**This repository builds a Docker image and knows nothing of where or how it runs.** What the image accepts is
in the README ("The image"): keep it in step with the code. Which version runs, with which settings,
containers, labels and volumes, is decided in personal-hub (`services/automations.yaml`), and so is running this
checkout on the local hub (there: `make dev service=automations`).

**A release** is a GitHub release `vX.Y.Z` on `main` (`gh release create v1.2.3 --generate-notes`): it runs the
checks and publishes `tkotosz/personal-hub-automations:X.Y.Z`, once; the tag is the only version. Its notes say
when a release needs a new setting, container or event label, which then changes in personal-hub with the version.

- Hub conventions as plain code: `src/Presentation/Http/GraphQL/` (the subgraph, resolvers
  running use cases; expected problems as `userErrors`, a `BrokenPipe` as a GraphQL error),
  `src/Presentation/Http/Operations/` (health, metrics, tool file), `src/Presentation/Events/`
  (the queue's bindings and the handler: one use case per event type, deduplicated by event id),
  `src/Presentation/Cli/` (`db:migrate`, `worker:run`), `config/services.php` (database, broker,
  outbox, logger, catalog, the HTTP calls, the runs kept, the spans). Notifications and runs
  finished are recorded through `EventRecorder` (`OutboxAnnouncements`), in the transaction open
  on the connection, if any.
- A rule's run belongs to the chain of what started it: it keeps that trace (`runs.trace`), and each
  later step goes on in it (`Chain`, `AdvanceDue`), so what the run announces, and what the services
  it calls announce, shares the trace of the event it started on. A scheduled run has a trace of its
  own. The hub's journal finds chains by trace id.
- Turnout's runs (not a rule's runs): the runs where a step threw are kept in `var/traces/`
  (`Traces`: no values, 200 a pipeline), a named volume in production (README "Failed runs");
  every run and stage is a span (`Spans`, the container's `Observer`), nested in the request's or
  the event's span; the kernel's log line for a step that threw carries `runId` beside `traceId`.
  Use cases run from resolvers, the event handler and the worker through `Pipelines::run()`, so
  they are kept, logged and traced as requests are. The tests keep no runs (`TestContainer`:
  `Traces => null`).
- The rule document's shape and the run engine's rules are in `README.md` and `features/`; a
  change to either changes both. The engine is `src/Application/Shared/RunSteps.php`.
- The labels in personal-hub's `services/automations.yaml` describe the service to the platform (its
  `contract/labels.md`): keep `personal-hub.events.publishes` / `.consumes` in step with what the
  code records and with `Subscriptions`; a volume a container writes to, besides
  `<service>-cache`, is listed in `personal-hub.writable-volumes` (the traces' volume is).

- Layers: `src/Domain/` (the model, the interfaces of what it needs), `src/Application/<UseCase>/`
  (a use case: a command in, a domain result or domain errors out; `Data/`, `Component/`,
  `Error/`, and `ReadModel/` for one that only reads), `src/Infrastructure/` (adapters of the
  domain's interfaces and of the read models, listed in the adapters' phpat rule), and the ways in,
  `src/Presentation/Http/` and `src/Presentation/Cli/`. Dependencies point inward, checked by
  PHPStan (`tests/Architecture/Layers.php`, phpat): what the inner layers may use is listed;
  a package or PHP class a layer needs is added there, on purpose.
- The application over HTTP is one pipeline (`src/Presentation/Http/Api.php`): endpoints named in
  `Pipeline::choose(...)` by class, listed by hand, then what is left answered. Nothing is found
  by scanning: an endpoint answers requests only once `Api` names it. Console commands are listed
  by hand in `src/Presentation/Cli/Cli.php`.
- An endpoint, a use case, a command, and a flow several share, is a class making its pipeline:
  the flow returned by `__invoke()`, its `@return` naming the errors it can give, its steps named
  by class (`->pipe(SaveNote::class)`). The kernel has the container make every class named; a
  class's dependencies go in its own constructor, never passed along.
- A console command is marked `#[Command('group:name', …)]`: from its input class (constructor
  parameters marked `#[Argument]` / `#[Option]`) to an `Outcome`, every error answered
  (`SomethingBroke` last).
- Steps are small classes with typed `__invoke()`. A domain error is a value returned, never an
  exception thrown.
- A value with a rule is a value object (`NoteText`: a private constructor, `from()` giving the
  value or a domain error, `asString()`, `equals()`); what holds one holds a valid one. Every
  dependency is required: no optional constructor argument with a default object.
- PHP's functions that fail by returning `false` are called as their `Safe\` versions
  (`use function Safe\fopen;`); PHPStan reports one that isn't. An adapter catches Safe's
  exceptions and throws what its interface promises. Where `false` is an answer, PHP's own
  function stays, the rule silenced on that line with the reason.
- The container builds classes from their constructors. `config/services.php` defines only what
  it can't build: an interface's class, a class built from settings.
- Tests, five kinds, one example of each to copy (README "Testing"):
  - business rules only as scenarios in `features/` (Behat, the `application` suite: the use
    cases on the application's container with the in-memory adapters, `tests/TestContainer.php`),
    in the business's words; one feature and one context per use case (`tests/Application/`),
    shared contexts for steps more than one feature uses, the last use case's result in
    `LastResult`, every context listed in `behat.php`; no base contexts; contexts take services as
    typed step or constructor parameters (Behat autowires them; no container lookups in steps),
    check with `webmozart/assert`;
  - unit tests (`tests/Unit/`) for a component's edges;
  - a port test for each endpoint and command (`tests/Ports/`): the translation only, the use
    case replaced by a stand-in (`StandIn::giving(...)`, `Pipelines::with([UseCase::class => ...])`):
    the command it received, and each result and error answered;
  - a contract test for each interface the application tests fake (`tests/Contract/`): the same
    cases for the in-memory and the real adapter, through a data provider;
  - end to end (`tests/EndToEnd/`): a few, through the booted kernel.
  A behavior is tested at one level only. The conventions are tested too
  (`tests/Architecture/ConventionsTest.php`, PHPUnit): every context is listed in `behat.php`,
  every endpoint is named in `Api` and every command in `Cli`; a failure names the line to write.
  A service that drops a convention deletes its test.
- `composer.lock` is committed. CI (`.github/workflows/ci.yml`) installs from it and audits it
  (`composer audit --locked`), weekly too. Composer runs on the host (it needs git for the VCS
  repositories): `composer require … --ignore-platform-req=ext-amqp
  --ignore-platform-req=ext-opentelemetry --ignore-platform-req=ext-pdo_pgsql`.
- Check every change with `make test` (Behat, PHPUnit) and `make lint` (PHPStan level max,
  strict rules, the layers; PHPCS: PSR-12, and classes imported with `use`, root-namespace ones
  too: `use RuntimeException;`, never `\RuntimeException`; `vendor/bin/phpcbf` fixes what it
  reports, long lines are wrapped by hand).

## Finding your way

Read the service's shape and its runs as text before opening files (`vendor/bin/turnout`, on the
host after `composer install`, or in the dev container: `docker compose -f compose.dev.yaml run --rm --no-deps automations-dev
vendor/bin/turnout …`; on the host, PHP warns that the
opentelemetry extension is missing: harmless here):

- `vendor/bin/turnout map`: every route and console command, one block each: its stages with
  their file and line, the errors each stage gives, what answers them, and `⚡` on a stage that may
  throw. `turnout map <text>` shows only the routes and commands whose name, path or class holds
  the text; `--no-files` leaves the files out. The GraphQL endpoint is one route: the use cases its
  resolvers run are in `src/Presentation/Http/GraphQL/AdminSubgraph.php`, the event handler's in
  `src/Presentation/Events/HandleEvent.php`, the worker's (the scheduled rules, the runs taken up,
  the purge) in `src/Presentation/Cli/Worker/Work.php`.
- `vendor/bin/turnout runs`: the runs kept in `var/traces/`, newest first, one line each: when,
  the label, the outcome (a value, which error, or broken) and the stage that broke. `--failed`
  shows the failed runs only.
- `vendor/bin/turnout run <id>`: one run, stage by stage, nested stages indented, each with its
  rail and its time, and where a stage threw, the exception with its file and line. Production
  keeps no values.
- `runs` and `run` take `--traces <folder>` for runs copied from elsewhere: production's, copied
  by personal-hub's `bin/run-fetch` (README "Failed runs"). A log line's `runId` names the run.
- `vendor/bin/turnout view`: the same on boards, in the browser, for a person to look at.

## Pitfalls

Each with what to do instead. Add one when you find it; one fixed in Turnout or the SDK leaves the
list.

- List cursors: the SDK's `Connection::encodeCursor()` / `decodeCursor()` hold an id (a UUID),
  as the example's list pages by id. A list paged by offset writes and reads its own cursor (the
  offset, base64; bills' and matters' `Arguments::cursor()` / `paging()`): `decodeCursor()`
  refuses an offset, and every `after` would give the first page again.
- Behat: one step text has one definition, whatever its keyword. A method marked `#[Given]` and
  `#[When]` with the same text is defined twice and fails every scenario; give it one of them, or
  two different texts ("the owner corrected", "the owner corrects").
- PHPStan reads no `@param` PHPDoc on an arrow function, so a handler typed there loses what the
  PHPDoc said (`Invalid<InvalidName>` read as `Invalid`). A handler taking `Invalid<X>`, or
  anything only PHPDoc can say, is a class with a typed `__invoke()`, or a named function.
- `Pipeline::validateAll()` gives each part's value with its type widened: a part giving a
  `non-empty-string` arrives as `string`. The step after it takes the wider type, and checks the
  value again where the narrower one matters (a value object's `from()`).
- A command that runs as long as its container (`worker:run`) is one run with one span, open all
  that time: whatever its rounds do would be one trace of the worker's whole life. Each round runs
  on the root context (`Context::getRoot()->activate()`, detached after it: `Work::round()`), so
  its spans start traces of their own; a scheduled job added to the worker runs inside a round.
- The container builds a use case's steps when `Pipelines::run()` resolves it, before its run
  starts: a dependency that can't be built (the database not there when `PDO` is made) throws from
  `Pipelines::run()`, and no run of the use case is kept. Over HTTP the request's run is kept (the
  GraphQL stage broke); in the worker the round fails and is logged.
- While the database restarts (a platform deploy can recreate it), every use case the worker runs
  would break and be kept as a failed run, paging "Something broke". A worker round asks the
  database first (`Work::databaseAnswers()`) and is skipped with a warning while it does not
  answer; a use case added to the worker runs inside a round, after that check.
