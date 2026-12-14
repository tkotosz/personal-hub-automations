# automations

A [personal-hub](https://github.com/tkotosz/personal-hub) service built with the
[Turnout](https://turnout.readthedocs.io/) framework. It meets the platform's service contract
(personal-hub `docs/architecture.md`, section 7) and is the template new Turnout services are
made from: copy it, run `bin/rename <name>`, replace the example.

- **Admin GraphQL** at `/graphql/admin`: a Federation v2 subgraph (`schema/admin.graphql`,
  tkotosz/graphql-federation), each field resolved by running a use case.
- **Events** as CloudEvents on the `events` exchange: recorded in an outbox table in the change's
  transaction, sent by the worker; the events it listens to taken from its own queue and handled
  once each (tkotosz/cloudevents-outbox, `Pdo\` and `Amqp\`).
- `GET /health`, `GET /metrics` (Prometheus text, `automations_…`), `GET /mcp-tools/admin.graphql`
  (its tools for Claude).
- **Logs** as JSON lines on the error output with `service`, `correlationId`, `traceId`; the
  correlation id from the gateway's `x-correlation-id` (a PSR-15 middleware); **traces** through
  OpenTelemetry's PSR-15 and PDO instrumentation, continued by the event consumer.
- **Migrations** (`migrations/*.sql`, `Turnout\Database\Migrations`) in the `-migrate`
  container, which also declares the service's queue.

The example: a note written through GraphQL (`createAutomationsNote`) is kept and announced
(`automations.note.created`); the service's own consumer takes that event from its queue and marks
the note acknowledged (`acknowledgedAt`), once.

## Running it

personal-hub runs beside it (`../personal-hub`, `make up` there):

```sh
make up        # .env.docker with its database and broker user (bin/add-service), build, start, compose the schemas
make test      # Behat and PHPUnit in a container (the contract tests on the service's own database)
make lint      # PHPStan (level max, the layers) and PHPCS
make down
```

In personal-hub, `make contract-verify` checks it with the other services.

## A new service from it

```sh
cp -r personal-hub-turnout-automations personal-hub-<name> && cd personal-hub-<name>
rm -rf .git .env.docker vendor var && git init -b main
bin/rename <name>                 # every automations / Automations in the files
composer update --lock            # the package's new name in composer.lock
make up && make test && make lint
```

Then replace the example with the service's own: `src/Domain`, `src/Application`,
`migrations/001-notes.sql`, `schema/admin.graphql`, `mcp-tools/admin.graphql`,
`src/Presentation/Events/Subscriptions.php` and `HandleEvent`, the labels
`personal-hub.events.*` in `compose.yaml`, `features/` and `tests/`.

## Layout and tests

As the Turnout skeleton (see `AGENTS.md`): `src/Domain/`, `src/Application/<UseCase>/`,
`src/Infrastructure/` (PostgreSQL, in memory), and the ways in: `src/Presentation/Http/`,
`src/Presentation/Cli/` (`db:migrate`, `worker:run`) and `src/Presentation/Events/`. The five
kinds of tests, one example of each: `features/` (Behat), `tests/Unit/`, `tests/Ports/`,
`tests/Contract/` (in memory and PostgreSQL), `tests/EndToEnd/`.
