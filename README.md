# automations

One [personal-hub](https://github.com/tkotosz/personal-hub) service runs owner-defined
rules and reminders. A Turnout worker handles events, time and the transactional outbox.
The Hub Notifier handles delivery.

## Try it locally

Run `make demo` with Docker Compose. With a fixed clock, the test kernel previews the
[next ten weekday mornings](docs/weekday.json), creates the rule and a dentist reminder
through the admin subgraph, moves forward one day and runs the worker use cases.
Look for `SUCCEEDED`, one agenda entry and two notification requests. The demo uses
in-memory adapters and SQLite, with no broker, network delivery or Hub credentials.
`make check` also exercises real PostgreSQL in the standalone Compose project.
See [verification and integration decisions](docs/verification.md).

Use a fresh database for this version. Migration 005 adds storage without converting
existing rules, runs or reminders. Rollout and any data transfer need a separate cutover.

## A rule

A rule has a name and a document. The admin app edits the document as YAML; the API takes and
gives it as JSON. Omitted `version` defaults to 2.

```yaml
version: 2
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

- Choose one trigger. `event` names an advertised `service.entity.action` type.
  `manual: { inputs: { distance: Int, name: String } }` declares required inputs.
  Types are `ID`, `Int`, `Float`, `String`, `Boolean` and `JSON`. An untyped list
  of required names is also accepted. Use `schedule` for a timed start.
- Write 1 to 50 ordered steps. Each has one action, an optional unique `id` and an
  optional `if` condition or list. A false `if` skips just this step. `check` stops
  the run quietly on a false condition. `stop: true` ends it unconditionally.
- `call` names an offered action. Its `inputs` are the tool variables. Use
  `allowDestructive: true` for a destructive action. Results contain the operation's
  `data`. The catalog supplies variable types, read/write effects and destructive
  flags. Automations checks scalars, lists, required arguments and known manual
  input types. The recipient validates custom input fields and enum members.
- `wait` takes one event or a list. `match` compares fields such as `data.id`,
  `subject` and `source`. The first matching envelope becomes the result.
  `timeout` defaults to `1d`. Both timeout and `delay` accept up to `7d`.
- `notify` takes `title`, optional `text`, an admin path `link`, `urgency`
  (low, normal or high), `channels` (push, email, push-then-email or both)
  and `expiresIn` (a duration from the request). `reminder` takes the definition
  below plus an optional stable `key` scoped to the rule. Without a key the run and
  step identify the reminder. Its result exposes the reminder fields.
- `ask` puts a question to the owner, with choices that carry what they do: see "Questions for the
  owner" below. The run does not wait for the answer. Its result is `{ id }`.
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

## Questions for the owner

An `ask` step, or an agent through `askAutomationDecision`, asks the owner to decide. The question waits
on the admin app's page To decide (`/decisions`) and as a notification:

```yaml
- ask:
    question: "The water bill is {{ steps.mail.message.amount }}. Archive the mail?"   # at most 200 characters
    text: "{{ trigger.data.subject }}"    # optional
    link: /mail                           # optional: where to read more, an admin path
    key: "{{ trigger.data.id }}"          # optional: asked once for this key by this rule
    expiresIn: 14d                        # optional: otherwise it waits until it is answered
    urgency: normal                       # optional: the notification's
    choices:                              # 1 to 5, each with a label of its own (at most 60 characters)
      - label: Archive it
        do:                               # up to 10 steps, as a rule's; none: the answer is only kept
          - call: mail_update
            inputs: { messageId: "{{ trigger.data.id }}", inbox: false }
      - label: Leave it
```

- **The answer** starts a run of its own with the choice's steps, so a question may wait longer than a run
  lives. The steps refer to the asking rule's trigger and earlier steps, and to each other (unnamed ones are
  `do1`, `do2`, ...). What was known is kept with the question; a value is never read as a reference again.
- **Checked when asked**, as a rule is. A choice may hold every kind of step but `ask`, and no `once` or
  `oncePer`. A destructive tool needs `allowDestructive: true`.
- **What a choice does is shown** to the owner from its stored steps (`choices.actions`), with their inputs.
- **Only the owner answers:** `answerAutomationDecision` takes an answer from the admin app only
  (`x-hub-client`), and only one. An agent may therefore propose what it may not do itself. An agent reads and
  withdraws only what it asked.
- **What does not work is asked again:** when the answer's run fails, times out or ends `UNCERTAIN`, the
  question is open again with the `error`, and the owner is notified. A new answer cancels an unfinished run
  of the one before.
- **The notification** has a button for each choice when there are at most two, with labels of at most 30
  characters, and none has `allowDestructive`. A button's link carries a key that only the notification has.
  It is withdrawn once the question is settled in another way.
- Every change is announced as `automations.decision.changed` (`id`, `status`, `choice`: the label,
  `ruleId`). Ended ones are kept 90 days.

## Schedules and previews

| Example trigger value | Meaning |
| --- | --- |
| `{"schedule":{"at":"2031-01-15T09:00:00+01:00"}}` | One absolute start with explicit offset or Z |
| `{"schedule":{"cron":"0 8 * * 1-5","zone":"Europe/Budapest"}}` | Weekdays at 08:00 local time |
| `{"schedule":{"every":"1h","anchor":"2027-01-01T10:00:00Z"}}` | Elapsed intervals from a fixed instant |

Calendar fields are minute, hour, day of month, month and weekday. Use numbers,
`*`, lists, ranges, steps on ranges or wildcards, and `L` for the last day of
the month. Sunday is 0 or 7. When both day fields are restricted either may match.
Impossible dates are skipped. A missing wall time runs at the jump and a repeated
one runs at its first occurrence. The default IANA zone is `AUTOMATIONS_TIME_ZONE`
(Europe/Budapest). The daily and hourly shorthands `{every: day, at: "06:30"}`
and `{every: hour, at: ":15"}` still work. Intervals range from 1 minute to
366 days. Without an anchor the first slot is one interval after saving or enabling.

The worker checks pending starts and reminders every minute. A start has no run
until due. Inside `schedule`, `missed` defaults to `latest`. `skip` drops starts
at least 60 seconds late. `replay` starts the first ten due slots in order and
drops overflow. `expiry` discards slots older than the duration. Inspect
`nextStart` and `scheduleWarning` for the current plan and skipped work. By default
an overdue one-off runs once. Start keys survive the 30-day run purge.

Use `validateAutomationRule(document:, time:)` for problems and the next ten times.
`dryRunAutomationRule` also accepts an event envelope, inputs and a `results` map
by step id. Its decisions show resolved arguments, skips and missing paths. A missing
call, wait or reminder result ends the simulation with `UNKNOWN`. It performs no
writes, claims, service calls or notifications. `runAutomationRule` really executes,
including on disabled rules. Supply `input.requestId` to deduplicate a manual request.
When manually running an event rule, inputs also stand in for event data.

## Reminders and agenda

```graphql
mutation Dentist($d: JSON!) {
  createAutomationReminder(definition: $d, key: "dentist-appointment") {
    reminder { id occurrence dueAt nextAlert }
    userErrors { path code message }
  }
}
```

```json
{"d":{"title":"Call dentist","date":"2027-01-15","time":"09:00","sticky":true}}
```

`title` and local `date` (YYYY-MM-DD) are required. Optional fields include
`time` (HH:MM), `zone`, `type`, `sticky`, `closesItself`, a string `context` reference,
`link`, `urgency`, `channels`, `expiresIn`, `snooze`, `ageFrom` (year), `steps`, `repeat`
and an inclusive `until` date. `snooze` is how long the notification's Snooze button snoozes
(a duration such as `15m`, `1h` or `1d`; default `1d`); changing it plans nothing again. The due date is independent of the next alert.
The first occurrence is the supplied date. For later dates `repeat` uses the last
three cron fields. Examples include `* * 1-5`, `15 3 *`, `29 2 *` and `L * *`.

| Type | Default alerts |
| --- | --- |
| `at` (default) | At the time, default 09:00 |
| `event` with time | Previous day at 18:00 and one hour before |
| `event` all day | Three days before at 09:00 and on the day at 08:00 |
| `deadline` | 14, 7, 3, 2 and 1 days before at 09:00, on the day at 09:00, 13:00 and 17:00, then daily at 09:00 |

Override the warning list with up to 50 steps such as
`[{"days":2,"at":"09:00"},{"minutes":30}]`. Offsets count backwards by up
to 365 days or 525600 minutes. Overdue deadlines continue until completion
or the next occurrence's warnings. Missed alerts coalesce. Sticky repeats
request push hourly until the next warning, completion or the end of an event.

By default Done finishes the occurrence with all its later alerts (paid on the first warning is
paid), and an occurrence nobody answers stays open. With `closesItself: true` (a birthday, a coupon)
Done answers only the alert that is out or snoozed: the later alerts still come. Without one out,
Done finishes the occurrence. When its day is over the occurrence is done by itself, without a
notification: a series goes on to its next date, a one-off ends. A `deadline` that closes itself has
no overdue alerts. An alert snoozed past the day still comes, and the occurrence closes at the end of
that day.

A reminder's notification asks the notifier for a `group` (`reminder:<id>`, so a new alert replaces
the one shown), `sticky` as the reminder says, and two buttons: Done and Snooze (titled with the
`snooze` duration, "Snooze 1h"), whose admin links carry the occurrence the alert leaves the
reminder in. Its tap link is the reminder's own `link`, else `/automations/reminders/<id>`. An
hourly repeat is also `silent` and expires one hour after it is requested.

When a reminder with an alert out (one requested since it was last answered) is done, snoozed or
cancelled (also withdrawn by its source), the same transaction records
`automations.notification.withdrawn` for group `reminder:<id>`, titled "Done: <title>",
"Snoozed: <title>" or "Cancelled: <title>"; a snooze adds "Snoozed until 09:00" (the reminder's
zone, with the weekday and date when not the same day). A reminder answered with no alert out
publishes nothing. `doneAutomationReminder` and `snoozeAutomationReminder` take `fromNotification:
true` when the answer came from the notification's own button: nothing is published (that device
closed it already), but the alert counts as answered. The MCP tools leave it out.

`automationAgenda(from:, to:, first:, after:)` accepts local dates up to 366
days apart and returns one entry per occurrence, including open overdue items.
Read `automationReminder(id:)` for the latest `occurrence` token. Supply that
token and id to `updateAutomationReminder`, `doneAutomationReminder`,
`snoozeAutomationReminder` (absolute `until`) or `cancelAutomationReminder`.
A stale token is rejected. Done advances a series. Snooze replaces earlier
warnings. Cancel is a logical deletion that retains the key and closes the series.

`upsertAutomationReminder` and `withdrawAutomationReminder` use a stable key
and increasing `sourceRevision`. Equal revisions replay, older ones fail.
A date edit cannot reopen a completed obligation. Set `newOccurrence: true`
to start a fresh one. The admin API always uses the owner namespace. Other
sources are exercised through trusted test fixtures until Hub can authenticate
service identities. [Invoice follow-up](docs/invoice.json) uses the synthetic
publisher in [the scenarios](features/manage_reminder.feature). For a real
ID-only event, fetch the date with a call first.

## Execution and recovery

PostgreSQL indexes scheduled starts, reminder alerts and run wakeups in `work`.
A run transition updates that index through a trigger. The worker serializes
short state changes on one row for this single-owner workload. Transaction
rollback releases the claim on interruption. Schedule advancement, starts,
suppression and outbox requests commit with their corresponding state changes.
The worker repairs missing reminder plans. Edits replace future starts, while
active runs keep their original definition, revision and failure preference.
Disable and delete cancel unfinished runs. `cancelAutomationRun` stops one run.

Event receipts are keyed by source and id. Waits can see events recorded since
run start or the previous match, including during HTTP. At the timeout boundary
timeout wins. The worker commits a unique 60-second lease before HTTP and sends
a stable run/step `Idempotency-Key`. Recipients must support it for deduplication.
Late results from replaced claims are ignored. Reads, unavailable tools and
explicitly retriable business refusals back off 1, 5 and 25 minutes. Accepted
business codes count as success. Unclassified mutations are unsafe to repeat.
An ambiguous response or abandoned write becomes `UNCERTAIN`. Verify the effect
before using `resolveAutomationRun` with `ACCEPT` and the verified result, or
`RETRY` if safe. Cancellation cannot recall effects already sent.

Runs expire after `AUTOMATIONS_RUN_DAYS` (default 7, range 1–365). Finished
details are kept 30 days. Receipt bodies are cleared after retention when no
active cursor needs them. Credential-like field names are redacted on intake.
Avoid secrets in free text, inputs or tool results. The rule pauses and reports
when another run would exceed its limit of qualifying runs per hour: 20 by default,
or the rule's own optional top-level `maxRunsPerHour` (a whole number from 1 to 1000;
for example a rule on `mail.message.received` that must keep up with a burst of mail).
Counting starts at the first passed check, or immediately without checks. A failure or timeout
requests one linked notice unless `notifyOnFailure` is false.

`/metrics` exposes worker heartbeat and health (three-minute threshold), oldest
overdue work, pending retries, schedule warnings and runs by status, including
`UNCERTAIN`, `FAILED` and `TIMED_OUT`.

## How it reaches the hub

- **The catalog:** personal-hub's `bin/compose-schema` writes `var/catalog/` (the running
  services, the events they publish, their admin tool files; personal-hub
  `contract/mcp-tools.md`, "The catalog for automations"), mounted read-only
  (`AUTOMATIONS_CATALOG`). It is read again whenever a file changed.
- **Calls:** a step's operation goes to the owning service's admin subgraph on the platform
  network as the owner (`OWNER_TOKEN`), as
  gateway-admin sends it. An operation that reads fields another service adds through federation
  fails as a step.
- **Events:** its queue is bound to every event type (`*.*.*`); the worker takes each event
  (rules started, waits ended), then takes the runs with something to do as far as they go, then
  sends the outbox. `automations.run.finished` carries `id`, `ruleId` and `status`; a run that
  stopped with nothing done (only checks looked at, steps skipped) ends without one.
  `automations.reminder.changed` carries `id`, `revision` and optional `ruleId`.
  `automations.notification.requested` carries the notification and a stable
  `dedupeKey`. A successful step means requested. Notifier handles delivery,
  fallback, quiet hours and history. Omit the link for the notifications screen.
  `automations.notification.withdrawn` (`dedupeKey`, `group`, `title`, `text`) tells the notifier a
  reminder's alert is settled: see "Reminders" below.
  Other services can still request immediate notifications directly.

## Working on it

```sh
make test      # Behat and PHPUnit, with a PostgreSQL of their own
make lint      # PHPStan (level max, the layers) and PHPCS
make dev-down  # stop their PostgreSQL
```

They need only Docker. To run a checkout on a local personal-hub: `make dev service=automations` there; its
`make contract-verify` checks the service with the others.

## The image

`tkotosz/personal-hub-automations:X.Y.Z`, published by the release `vX.Y.Z`. HTTP on port 8080: `/graphql/admin`, `/mcp-tools/admin.graphql`, `/health`, `/metrics`.

| Setting | What it is |
|---|---|
| `DATABASE_URL` | PostgreSQL, `postgresql://user:password@host:5432/database` |
| `MESSAGE_BROKER_URL` | RabbitMQ with the events exchange, `amqp://user:password@host:5672/%2f` |
| `OWNER_TOKEN` | The owner's identity: the rules' calls go out as the owner's |
| `AUTOMATIONS_CATALOG` | The folder with the hub's catalog, mounted read-only |
| `AUTOMATIONS_TIME_ZONE` | Whose time the schedules follow |
| `AUTOMATIONS_RUN_DAYS` | After how many days an unfinished run expires (7) |
| `OTEL_*` | OpenTelemetry's own settings; off without `OTEL_PHP_AUTOLOAD_ENABLED=true` |

| Command | When |
|---|---|
| (the image's own) | The HTTP server |
| `vendor/bin/turnout db:migrate` | Once before each new version starts |
| `vendor/bin/turnout worker:run` | Always running: takes the events, runs the steps, starts the scheduled rules, sends the events |

It writes to `/tmp` and to `/app/var/traces` ("Failed runs"), the volume `automations-traces` on the hub.

## Failed runs

Turnout's runs, not a rule's: a run where a step threw (a request, a command, a use case run from
a resolver, the event handler or the worker) is kept as a file in `var/traces/`, on the volume
`automations-traces` (it lasts across versions). Only the failed runs, without values (requests and data may be personal): what
ran, on which rail, how long, and what threw where. At most 200 a pipeline, the oldest removed
first. The tests keep none.

The log line of a step that threw names its run (`runId` beside `traceId`); so does its span in
the monitoring (`turnout.run_id`): every run and each of its stages is a span
(`tkotosz/turnout-opentelemetry`), nested in the request's or the event's span. The run's file is
`var/traces/<pipeline>/<runId>.json`, its pipeline's document in `var/traces/_pipelines/`.

To replay one, copy the pipeline's folder and `_pipelines/` from where it runs (personal-hub's
`bin/run-fetch automations <run id>` does, and prints the folder), then, here, on the host:

```sh
vendor/bin/turnout view --traces <that folder>   # on boards, in the browser
vendor/bin/turnout run <run id> --traces <that folder>   # as text
```

In a running container: `vendor/bin/turnout runs --failed`.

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
send a real notification without claiming. Claims survive edits and run pruning until rule deletion.
For a batch of sync.item.received events, a check followed only by a keyed notification cannot
feed itself, so this exact shape is exempt from the starts per hour loop guard.

Conditions accept hasAny (exact intersection with a list), hasPhrase (any listed phrase, whole
words, ignoring case and punctuation) and lacksPhrase (none of them). For a minimum year of
2026 compare {{ trigger.data.fields.year.0 }} with greaterThan 2025. Missing years wait.
