# Event Loader

A distributed event loader for PHP 8.1+ and Symfony.
The loader pulls events from many remote sources and stores them in one central database.
Many loader instances can run together on different servers without conflicts.

## What this project is

This is a test task. It shows the **design** of the event loading system
and the **full implementation** of the main orchestrator class `EventLoader`.

Other parts of the system are defined as PHP interfaces only:

- `EventStorage` (the database writer)
- `EventSource` and `EventSourceRegistry` (the remote sources)
- `SourceRateLimiter` (the 200 ms gap enforcer)

The test task does not ask for these to be implemented.
The unit tests use PHPUnit mocks for them.

One concrete adapter is included: `SymfonyLockAdapter`.
It wraps `symfony/lock` so the `SourceLock` interface can be backed by
Postgres advisory locks in production with no extra code.

## Requirements

You can run the project in two ways:

- With Docker (no local PHP needed). This is the easiest way.
- Without Docker: PHP 8.1+ and Composer on the host.

For production, Postgres 9.6+ is also needed for the suggested setup
(advisory locks and the `source_rate_state` table).

## How to install and run the tests

### With Docker (recommended)

```bash
docker build -t event-loader .
docker run --rm event-loader
```

The first command builds the image. It installs PHP 8.2, Composer,
and the project dependencies. The second command runs the PHPUnit suite.

You can also use docker compose:

```bash
docker compose run --rm app
```

To run a single test or use any other Composer/PHPUnit option, pass the
command after the image name:

```bash
docker run --rm event-loader vendor/bin/phpunit --filter commits_events
```

### Without Docker

Needs PHP 8.1+ and Composer on the host.

```bash
composer install
composer test
```

Or run PHPUnit directly:

```bash
./vendor/bin/phpunit
```

The tests cover the `EventLoader` behaviour:

- Events from the source are saved to storage.
- A source is skipped when another loader holds the lock.
- A source error is logged and the lock is released.
- Empty fetch results do not call `commit`.
- The rate limiter and the fetch are called in the correct order.
- Every source is visited once per loop pass.
- The lock is released after a successful pass.

## File layout

```
src/EventLoading/
    Source/
        Event.php                    # event DTO
        EventSource.php              # interface: one remote source
        EventSourceRegistry.php      # interface: list of sources
        EventSourceUnavailable.php   # exception: source is down
    Storage/
        EventStorage.php             # interface: database writer
    Coordination/
        LockHandle.php               # interface: a held lock
        SourceLock.php               # interface: per-source mutex
        SourceRateLimiter.php        # interface: 200 ms gap
        SymfonyLockAdapter.php       # concrete: SourceLock via symfony/lock
        SymfonyLockHandle.php        # concrete: LockHandle wrapper
    Loader/
        EventLoader.php              # the main orchestrator
    Command/
        LoadEventsCommand.php        # Symfony Console entry point

tests/EventLoading/Loader/
    EventLoaderTest.php              # unit tests for the orchestrator
```

## How the loader works

The `EventLoader` runs an endless loop. Each loop pass visits every source
once in order (round-robin). For each source the loader does these steps:

1. Try to lock the source. If another loader has the lock, skip this source.
2. Wait until at least 200 ms passed since the last request to this source.
3. Read the cursor (the biggest event id we already saved for this source).
4. Mark the request time **before** the network call.
5. Fetch new events from the source.
6. Save the events to the database in one transaction.
7. Release the lock.

If a source is down, the loader writes a warning to the log and goes on
to the next source. The loop does not stop.

If nothing happened in a full pass (every source was locked by another
loader), the loader sleeps for 100 ms to avoid a busy loop.

## Key design decisions

### Why Postgres advisory locks and not Redis

Redis is a common choice for distributed locks. I did not use it here.

- Adding Redis means one more service to deploy, monitor, and keep alive.
- Redis locks use TTL. We have to pick a TTL that is longer than the slowest
  request. Too short means split-brain. Too long means slow recovery.
- Postgres advisory locks auto-release when the database connection closes.
  If the loader process dies, the connection ends and the lock goes away.
  There is no TTL to tune.
- The database is already required by the project. So this approach adds
  zero new infrastructure.

Redis would be a better choice if we needed very high lock rates
(more than ~10000 per second) or sub-millisecond latency. We do not.

### Why the cursor is derived in SQL

The cursor for a source is the biggest event id we already saved.
We do not store it in a separate cursor table. We read it like this:

```sql
SELECT COALESCE(MAX(event_id), 0) FROM events WHERE source_name = ?;
```

This means:

- The cursor cannot get out of sync with the events.
  They are the same piece of state.
- The atomicity of "save events and move the cursor" is **structural**.
  There is no second write to remember. `commit` is just an insert.
- `getCursor` is a fast index-only scan if we have a
  `(source_name, event_id)` primary key, which we want anyway for
  the duplicate-safe insert.

Trade-off: if events are ever deleted from the table, `MAX(event_id)`
can go down. In that case, switch to a high-water-mark column in a
separate `source_cursor` table. The interface stays the same.

### Why duplicate transports can still happen

The task asks that no event id is sent over the network twice.
We treat this as a strong invariant under **normal operation**.

If the loader fetches events but then crashes before `commit`, the cursor
does not move. The next loader will fetch the same events again. This is
the only case where the same event id crosses the network twice.

We handle this with idempotent inserts:

```sql
INSERT INTO events ... ON CONFLICT (source_name, event_id) DO NOTHING;
```

So the database stays correct even if a batch is fetched twice during a crash.
The "duplicate transport" is real in the crash case. The "duplicate data" never is.

A stricter design (zero duplicate transports under any failure) would need
fencing tokens passed from the lock to the storage. This is out of scope here.

### Why the 200 ms gap is global

All loaders share the same `source_rate_state` table. The rate limiter reads
and writes the `last_request_at` value through this table. So the 200 ms gap
is the same for all loaders on all servers.

The loader writes the request time **before** the network call.
If the network call is slow and the loader holding the lock dies mid-fetch,
the lock auto-releases and the next loader will see a recent `last_request_at`.
It will wait the remaining time before its own request. So the 200 ms gap
holds even across crashes.

## How to use the loader in production

The main loader is wired through Symfony DI. Example `services.yaml`:

```yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true

    App\:
        resource: '../src/'

    # Postgres advisory lock store for symfony/lock.
    Symfony\Component\Lock\Store\PostgreSqlStore:
        arguments:
            $connOrDsn: '%env(DATABASE_URL)%'

    Symfony\Component\Lock\LockFactory:
        arguments:
            $store: '@Symfony\Component\Lock\Store\PostgreSqlStore'

    App\EventLoading\Coordination\SourceLock:
        class: App\EventLoading\Coordination\SymfonyLockAdapter

    # The other interfaces need concrete classes for production.
    # They are not part of this test task.
    # App\EventLoading\Storage\EventStorage: '@App\Infrastructure\Storage\PostgresEventStorage'
    # App\EventLoading\Source\EventSourceRegistry: '@App\Infrastructure\Source\StaticRegistry'
    # App\EventLoading\Coordination\SourceRateLimiter: '@App\Infrastructure\Coordination\PostgresRateLimiter'
```

Run the loader:

```bash
bin/console events:load
```

Stop the loader:

```bash
kill -TERM <pid>
```

The command handles SIGTERM and SIGINT. The loader finishes the current
source and then exits. No data is lost because the storage commit is atomic.

## Suggested database schema

```sql
CREATE TABLE events (
    source_name TEXT   NOT NULL,
    event_id    BIGINT NOT NULL,
    payload     JSONB  NOT NULL,
    PRIMARY KEY (source_name, event_id)
);

CREATE TABLE source_rate_state (
    source_name      TEXT PRIMARY KEY,
    last_request_at  TIMESTAMPTZ NOT NULL
);
```

The events table primary key gives:

- fast `MAX(event_id)` lookups for `getCursor` (index-only scan)
- duplicate-safe inserts via `ON CONFLICT DO NOTHING`
- one unique row per (source, event id) pair

The `source_rate_state` table holds one row per source.
It is small and stays small.

## What is NOT in this submission

To match the test task scope ("minimal code to meet the requirements"),
the following are not implemented:

- A concrete `EventStorage`. The PHPDoc describes the schema and the
  expected SQL.
- A concrete `EventSourceRegistry`. A real one reads from config or DB.
- A concrete `SourceRateLimiter`. The PHPDoc describes the schema and
  the expected SQL.
- A concrete `EventSource`. The format and protocol depend on the source.
- The Symfony framework kernel. The `LoadEventsCommand` is wired through
  standard Symfony DI when used inside a Symfony app.

The unit tests use PHPUnit mocks for all of the above. They show that the
orchestrator does the right thing for every important case.
