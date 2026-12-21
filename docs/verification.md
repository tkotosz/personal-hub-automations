# Automations v2 local verification

On 2026-12-21, `make check` passed 69 Behat scenarios (642 steps), 67 PHPUnit tests
(410 assertions), PHPStan at maximum level and PHPCS. `make demo` returned a successful
morning run and a single dentist agenda entry, with two notification requests.

The checks used synthetic data. To reproduce the isolated setup alongside another
development database, choose a fresh Compose project name and free loopback port.
The standalone database uses tmpfs. The following commands need Docker Compose
with support for `!override`.

```sh
override=$(mktemp)
cat > "$override" <<'YAML'
services:
  database:
    ports: !override ["127.0.0.1:59108:5432"]
YAML
dev="docker compose -p automations-v2-local -f compose.dev.yaml -f $override"
make check DEV="$dev"
make demo DEV="$dev"
$dev down
rm "$override"
```

The PostgreSQL tests use two connections to exercise competing claims, restart,
stale result fencing, a successful remote write followed by a failed database
save, snapshot edits, early completion events, timeout and outbox rollback.
The test kernel validates the admin operations against the federated service
schema after stripping the gateway directive. Video and movie scenarios use
stand-ins. The checks did not run a composed Hub, real broker, device delivery,
external services or a live identity provider.

## Integration decisions

- A single owner has little contention. Local transitions lock the worker row
  until commit. A database disconnect releases it. Only HTTP calls need a
  longer lease and a fencing token. Serializing local changes limits throughput
  but keeps suppression, event handling and state transitions atomic.
- The mounted catalog offers operations and their variables. It supplies neither
  a complete input schema nor retry guarantees for mutations. Custom input and
  output paths depend on the receiving service. A stable request header helps
  only where recipients implement idempotency.
- Use numeric cron with a shared local-time calculator for previews, workflow
  starts and reminder dates. One slot per minute and a ten-slot replay cap
  bound catch-up. The worker polls starts and reminders once a minute.
- Reminder cancellation retains a closed record for replay protection. The
  admin API fixes the source to the owner. A future adapter must derive a
  service identity from authenticated Hub credentials. The inventory fixture
  exercises the internal boundary. No service identity field is accepted
  from GraphQL clients.
- Admin reminder pages and notification actions require separate integration.
  Notification requests may already be queued when a reminder changes. Existing
  data needs a separate migration and rollout before use with this version.
