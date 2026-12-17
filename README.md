# automations

The [personal-hub](https://github.com/tkotosz/personal-hub) app for the owner's rules: "when this
happens, do that", across the hub's services, without changes in those services. A rule starts on
an event a service publishes, on a schedule, or by hand, and runs steps: it calls the services'
tool operations (the same ones Claude uses), checks conditions, waits for events or for a time,
and notifies the owner's phone. Rules are made in the admin app or by asking Claude
(`automations_*` tools). Built with the [Turnout](https://turnout.readthedocs.io/) framework.

## A rule

A rule has a name and a document. The admin app edits the document as YAML; the API takes and
gives it as JSON.

```yaml
trigger:
  event: activities.activity.imported     # or: schedule / manual, below
steps:
  - id: activity                          # optional: the name for references (default step1, …)
    call: activities_get                  # a tool operation (automationCatalog lists them)
    inputs: { id: "{{ trigger.data.id }}" }
  - check:                                # stops the run quietly unless every condition holds
      - { value: "{{ steps.activity.activity.startedAt }}", within: 48h }
  - id: render
    call: wornways_render
    inputs: { preset: highlight, activityIds: ["{{ trigger.data.id }}"], automatic: true }
    retryErrors: [NOT_IN_LIBRARY]         # userErrors with these codes are tried again (1, 5, 25 min)
  - id: done
    wait:                                 # until one of these events arrives (its result)
      - event: wornways.video.rendered
        match: { data.jobId: "{{ steps.render.renderVideo.render.id }}" }
    timeout: 6h                           # then the run fails
  - if: { value: "{{ steps.done.type }}", equals: wornways.video.rendered }   # any step: skipped unless it holds
    notify: { title: Highlight ready, text: "{{ steps.activity.activity.name }}", link: "/videos?video={{ steps.done.data.id }}" }
  - delay: 2d
  - call: wornways_delete_video
    inputs: { id: "{{ steps.done.data.id }}" }
    allowDestructive: true                # a destructive tool runs only with this
    acceptErrors: [NOT_FOUND]             # userErrors with these codes count as done
```

`docs/story-highlight.yaml` is the full story highlight rule.

- **Triggers:** `event: <type>` (any type a running service lists in its
  `personal-hub.events.publishes` label); `schedule: { every: day, at: "06:30" }` or
  `{ every: hour, at: ":15" }` (the owner's time zone, `AUTOMATIONS_TIME_ZONE`, Europe/Budapest by
  default; a minute the worker was down is not made up for); `manual: { inputs: [name, …] }` (only by
  hand, with those inputs). Any rule can also be run by hand: an event rule run by hand takes the
  inputs as the event's `data` too, to try it with made-up data.
- **Steps:** `call` (a tool operation; result: its `data`), `check` (conditions; when one does
  not hold the run stops quietly as STOPPED), `wait` (one event or a list; `match` compares fields
  of the event, `data.<field>`, `subject`, `source`; `timeout` up to 7d, default 1d), `delay` (up
  to 7d), `notify` (`title`, `text`, `link`: an admin path, `urgency`: low, normal, high). Any step
  may have `id` and `if`.
- **References:** `{{ path }}` in any text: `trigger.type`, `trigger.subject`, `trigger.data.…`,
  `trigger.inputs.…`, `trigger.time`, `steps.<id>.…`, `run.id`. A text that is only one reference
  takes the value as it is (a list, a number); inside a longer text it is written in. A path that
  leads nowhere is null.
- **Conditions:** `{ value: <value>, <operator>: <operand> }`, one operator of `equals`,
  `notEquals`, `in`, `notIn`, `exists` (true/false), `contains`, `greaterThan`, `lessThan`
  (numbers or times), `within` / `olderThan` (a time, against a duration: `48h`). A list of them
  holds when all hold. `matches` tests the whole text ignoring case, with `*` for zero or
  more characters. All other characters are literal.
- **Durations:** `30s`, `15m`, `2h`, `2d`.

For one-time alerts, set `once: true` inside the final `notify` step. The first automatic
run that reaches this step queues the notification and switches the rule off in the same
transaction. Later matches cannot queue another notification until the rule is enabled
again. A manual test sends a notification without changing the rule. See
`docs/movie-alert.yaml` for a movie release with words separated by dots.

Saving checks the document against the catalog and reports every problem at its place: an
unknown tool or input, a required input missing, a destructive tool without `allowDestructive`,
an event no service publishes, a reference to a step that does not come before, more than 50
steps.

## Runs

Each start of a rule is a run, kept with every step's inputs, result, error, tries and times,
for 30 days after it ends. A run waiting for an event or a time is in the database and survives
restarts; the same event starts a rule once. A call that cannot be run (the service down, GraphQL
errors) is tried again after 1, 5 and 25 minutes, and so is a call refused only with userErrors
the step lists in `retryErrors` (a file another service has not taken in yet); any other userError
fails the run at once (unless the step lists it in `acceptErrors`). A run that
fails or times out notifies the owner ("Automation failed"), unless its rule turns that off. Every
run's end is announced (`automations.run.finished`).

Limits: a rule whose runs count 20 times within an hour pauses itself and notifies the owner (so a
rule whose action causes its own trigger cannot loop); a run counts once it passes the rule's first
check, or from its start when the rule has no check, so runs a check stops at once (events the
rule is not about) never count; a run stops after 7 days (TIMED_OUT); turning a
rule off or deleting it cancels its unfinished runs.

## How it reaches the hub

- **The catalog:** personal-hub's `bin/compose-schema` writes `var/catalog/` (the running
  services, the events they publish, their admin tool files; personal-hub
  `contract/mcp-tools.md`, "The catalog for automations"), mounted read-only at `/catalog`
  (`PLATFORM_DIR`, `/opt/personal-hub` on the server). It is read again whenever a file changed.
- **Calls:** a step's operation goes to the owning service's admin subgraph on the platform
  network as the owner (`OWNER_TOKEN`, from `bin/add-service automations … --acts-for-owner`), as
  gateway-admin sends it. An operation that reads fields another service adds through federation
  fails as a step.
- **Events:** its queue is bound to every event type (`*.*.*`); the worker takes each event
  (rules started, waits ended), then takes the runs with something to do as far as they go, then
  sends the outbox (`automations.notification.requested`, `automations.run.finished`).

## Running it

personal-hub runs beside it (`../personal-hub`, `make up` there):

```sh
make up        # .env.docker with its database, broker user and the owner's token, build, start, compose the schemas
make test      # Behat and PHPUnit against a PostgreSQL of its own (no platform needed)
make lint      # PHPStan (level max, the layers) and PHPCS
make down
```

In personal-hub, `make contract-verify` checks it with the other services.

## Failed runs

Turnout's runs, not a rule's: a run where a step threw (a request, a command, a use case run from
a resolver, the event handler or the worker) is kept as a file in `var/traces/`, on the volume
`automations-traces` (`compose.yaml`; it lasts across deploys, in `/opt/services/automations` on
the server too). Only the failed runs, without values (requests and data may be personal): what
ran, on which rail, how long, and what threw where. At most 200 a pipeline, the oldest removed
first. The tests keep none.

The log line of a step that threw names its run (`runId` beside `traceId`); so does its span in
the monitoring (`turnout.run_id`): every run and each of its stages is a span
(`tkotosz/turnout-opentelemetry`), nested in the request's or the event's span. The run's file is
`var/traces/<pipeline>/<runId>.json`, its pipeline's document in `var/traces/_pipelines/`.

To replay one, copy the pipeline's folder and `_pipelines/` from the server (personal-hub's
`bin/run-fetch <service> <run id>` copies them into its `var/runs/<service>/`), then, here, on
the host:

```sh
vendor/bin/turnout view --traces ../personal-hub/var/runs/automations   # on boards, in the browser
vendor/bin/turnout run <run id> --traces ../personal-hub/var/runs/automations   # as text
```

Locally (`make up`) the runs stay in the local volume: `docker compose --env-file .env.docker exec
automations vendor/bin/turnout runs --failed`.

## Layout and tests

As the Turnout skeleton (see `AGENTS.md`): `src/Domain/` (rules, documents and their check,
runs, values and conditions), `src/Application/<UseCase>/` (SaveRule, SwitchRule, DeleteRule,
RunRule, TakeEvent, StartScheduled, AdvanceRuns, PurgeRuns, the reads; `Shared/RunSteps` is the
engine), `src/Infrastructure/` (PostgreSQL, in memory, the file catalog, the HTTP calls, the
outbox), and the ways in: `src/Presentation/Http/`, `src/Presentation/Cli/` (`db:migrate`,
`worker:run`) and `src/Presentation/Events/`. Tests: the business rules as scenarios in
`features/` (Behat, the story highlight rule end to end included), `tests/Unit/`, `tests/Ports/`,
`tests/Contract/` (in memory and PostgreSQL), `tests/Adapters/` (the catalog files and the HTTP
calls), `tests/EndToEnd/`; the layers and the conventions in `tests/Architecture/`.

### Keyed alerts

An optional top-level ruleKey (1–100 letters, digits, dots, underscores or dashes) makes another
create with the same key return the existing rule, even when disabled. Preserve it when editing.
Sources uses release_tt… for one movie's nCore alert. Deleting the rule frees its key.

A notify step can use oncePer with a single reference such as {{ trigger.data.fields.imdbId.0 }}.
Omit once. Automatic runs require a nonblank string or integer key of at most 512 bytes.
The first notification per rule and key claims the key in the outbox transaction. Manual runs
send a preview without claiming. Claims survive edits and run pruning until rule deletion.
For a batch of sync.item.received events, a check followed only by a keyed notification cannot
feed itself, so this exact shape is exempt from the 20 starts per hour loop guard.

Conditions accept hasAny (exact intersection with a list), hasPhrase (any listed phrase, whole
words, ignoring case and punctuation) and lacksPhrase (none of them). For a minimum year of
2026 compare {{ trigger.data.fields.year.0 }} with greaterThan 2025. Missing years wait.
