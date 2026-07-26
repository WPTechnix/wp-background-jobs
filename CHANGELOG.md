# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0] - 2026-07-25

### Removed

- **Recurring tasks.** The `Scheduler` class, the `Scheduling` namespace, and the
  `recurring()` / `unschedule_recurring()` methods on `Background_Jobs` have been
  removed. Use WordPress's native `wp_schedule_event()` or the Action Scheduler
  library for repeating work.
- **Date-based dispatch.** `dispatch_at()`, `dispatch_many_at()`, and their
  `Pending_Dispatch` equivalents have been removed. Use `dispatch()` with a `$delay`
  calculated from `DateTimeInterface::getTimestamp() - time()`.
- **`get_scheduler()`** removed from `Background_Jobs`.
- **`to_delay()`** private helper removed.

### Changed

- `Background_Jobs` constructor and `create()` factory no longer accept or
  construct a `Scheduler` instance.
- **Schema version bumped to `100003`; the `payload` columns are now
  `LONGBLOB`.** `serialize()` emits raw bytes for any job property holding
  non-UTF-8 data, which a `LONGTEXT` column under `utf8mb4` had stripped on the
  way in. The row inserted cleanly and then failed to unserialize on the way out.
  Existing installs migrate through `dbDelta` on the next `install()`.
- **An unknown `driver` option is now rejected** with an `InvalidArgumentException`
  instead of silently falling back to `async`. A site that asked for `sync` and
  quietly got background processing is a difference that surfaces far too late.
- **`Sync_Dispatcher` now drains every queue**, matching the async and cron
  dispatchers. Scoping to the dispatched job's queue meant a queue nothing was
  being dispatched to could never be processed under the sync driver, and that
  behaviour differed between a test run and production.
- **Instance keys are limited to 40 characters.** Longer keys produced table
  names past the 64-character database identifier limit, which failed to create.
- **`Config` now owns the cron hook, cron schedule and worker lock names**
  (`get_cron_hook()`, `get_cron_schedule_name()`, `get_lock_name()`), so
  `uninstall()` and the dispatchers can no longer drift apart.
- **`Worker` caps resolved max attempts at 254 rather than 255.** The retirement
  path for a job that crashes the process needs one countable increment above the
  maximum, and the `attempts` column saturates at 255, so a job configured with
  255 could never be retired.

### Fixed

- **A payload that threw while unserializing killed the whole worker run.**
  `Serializer::unserialize()` silenced warnings but not throwables, and PHP
  raises from inside `unserialize()` when a disallowed nested class is assigned
  to a typed property or a `__wakeup()` fails. The throwable escaped
  `Queue::pop()` and `Worker::run()`, and because the row stayed reserved every
  later run died on it too — one bad row stopped the queue permanently. Such
  payloads are now routed to the failures table like any other unreadable row.
- **`Installer::install()` recorded the schema version even when the tables were
  not created.** `dbDelta` reports problems by return value rather than by
  throwing, so a `CREATE TABLE` refused for want of privileges was recorded as a
  successful install and never retried, leaving every queue operation to fail
  silently. The tables are now verified before the version is stored.
- **A `reserve_timeout` of zero or less freed live reservations.** The reclaim
  threshold landed at or after the current time, so a worker still running a job
  could have it handed to a second worker. `Queue` now enforces a 30 second floor.
- **A throwing `{key}_job_processing` listener aborted the run** and left the
  reservation stranded until it timed out. The hook now runs inside the worker's
  guard, so a listener that fails is handled as a failed attempt and the job is
  retried.
- **The `{key}_memory_factor` filter could stall the worker.** A filter returning
  zero put the memory ceiling at zero and capped every run at a single job. The
  filtered value is now clamped the way the configured one is.
- **Queueing a job before `boot()` left the site with no cron watchdog.**
  `wp_schedule_event()` rejects a recurrence WordPress does not know about, and
  the custom interval was only registered from `schedule()`. `Cron_Dispatcher`
  now registers it before scheduling on either path.
- **The loopback worker could be killed mid-run.** `handle_request()` now calls
  `ignore_user_abort( true )`, since the request that started it deliberately
  drops the connection straight away.
- **`Installer` existence checks escape `LIKE` wildcards.** Table names contain
  underscores, which `LIKE` would otherwise treat as single-character wildcards.
- **`retry_failed()` could delete failures without re-queueing them.** If the
  `INSERT ... SELECT` failed (transient database error) the subsequent `DELETE`
  still ran, silently removing every row from the failures table. The DELETE is
  now skipped when the INSERT returns `false`.
- **`Queue::fail()` discarded the `delete()` result.** A job that was
  successfully recorded in the failures table but could not be removed from the
  active queue was reported as successfully failed. `fail()` now returns
  `$this->delete()` so the caller sees the full outcome.
- **`Worker::process()` fired the `{key}_job_processed` action even when
  `delete()` returned `false`.** The processed-action is now gated on a
  successful deletion, matching the contract.
- **`get_memory_limit()` did not treat the string `'0'` as unlimited.** Added
  `'0'` to the unlimited check alongside existing `'-1'` and empty-string
  guards.
- **`send_kick()` forwarded `$_COOKIE` without an escape hatch.** Added
  `{$key}_loopback_args` filter so callers can override cookies, headers, or
  any other `wp_remote_post` argument for the loopback kick.

### Security

- **`Queue::fail_raw()` no longer deletes the source row when the
  failures-table INSERT fails.** Previously a payload that could not be
  unserialized was silently dropped from both tables if the failure INSERT
  failed. The DELETE now only runs after a successful INSERT.

## [1.0.1] - 2026-07-17

### Changed

- **Docblock hygiene.** Stripped redundant `@var` annotations from natively-typed
  properties. Normalised `{@inheritDoc}` usage across all interface implementations
  and replaced docblocks that merely duplicated an inherited contract with
  `@inheritDoc`. Added missing `@inheritDoc` to test-double methods.
- **Override attribute.** Annotated every interface implementation and abstract
  override with `#[Override]`. The attribute is silently ignored below PHP 8.3
  and becomes a compile-time check when the engine supports it.

## [1.0.0] - 2026-07-12

Initial release: a zero-dependency, database-backed background job queue for
WordPress plugins.

### Added

- **Jobs.** Define background work as a class that extends `Job` and implements
  `handle()`. Public, protected, and private properties form the serialized
  payload, so keep them to plain, serializable data (closures and resources cannot
  be queued). The persisted id and attempt count are restored from dedicated columns
  after unserialization and are never trusted from the payload.
- **Dispatching.** `dispatch()` for a single job and `dispatch_many()` for a chunked
  bulk insert, plus `dispatch_at()` and `dispatch_many_at()` for absolute
  `DateTimeInterface` scheduling. Any dispatch accepts a per-second delay.
- **Named queues.** Route a job per class by overriding `get_queue()`, per instance
  with `on_queue()`, or per dispatch with the fluent
  `$jobs->on( 'emails' )->dispatch( $job )` chain. One worker drains every queue.
- **Three processing drivers.** `async` (default): one non-blocking loopback request
  per originating request plus a WP-Cron watchdog safety net. `cron`: the watchdog
  only. `sync`: inline execution for tests and local development.
- **Atomic reservation.** A compare-and-swap claim reserves each job, preventing
  double processing under concurrency on every MySQL and MariaDB version with no
  dependence on `SELECT ... FOR UPDATE SKIP LOCKED`. Attempts are counted at claim
  time, so a job that fatally crashes the PHP process still consumes an attempt.
- **Retries and failures.** Automatic retry on any `Throwable` with a configurable
  maximum attempt count (default 3) and exponential backoff (60s, 120s, 240s, up to
  a one-hour cap), both overridable per job and via filters. Exhausted jobs are moved
  to a dedicated failures table with the full exception trace. Manage them with
  `retry_failed()`, `purge_failed()`, `list_failed()`, and `count_failed()`.
- **Queue inspection.** `count_pending()`, `is_empty()`, and `purge_pending()` mirror
  the failed-job helpers. `count_pending()` and `is_empty()` include reserved
  (in-flight) and delayed rows; `Queue::count_available()` is the "runnable right
  now" count that drives scheduling.
- **Recurring tasks.** `recurring()` registers an interval-based WP-Cron task whose
  callback runs work through the durable queue (with retries and failure handling);
  `unschedule_recurring()` stops one, and all are cleared on `uninstall()`.
- **WP-CLI.** Commands registered under the manager key: `work`, `status`, `flush`
  (with `--failed`), `failed` (with `--queue` and `--limit`), and `retry`. The `work`
  command runs without the stampede lock for long-running, at-scale draining of large
  backlogs.
- **Configuration.** Every option has a default; override only what you need:
  `driver`, `max_attempts`, `time_limit`, `memory_factor`, `reserve_timeout`,
  `lock_time`, `cron_interval`, and `allowed_job_classes`.
- **Observability.** Action hooks (`{key}_job_processing`, `{key}_job_processed`,
  `{key}_job_released`, `{key}_job_failed`, `{key}_queue_empty`) and filters
  (`{key}_max_attempts`, `{key}_backoff`, `{key}_time_limit`, `{key}_memory_factor`,
  `{key}_cron_interval`, `{key}_loopback_sslverify`). No runtime dependencies, so you
  bring your own logger.
- **Conflict-free, per-instance schema.** Table names, option names, hook names, and
  the cron schedule are all derived from a per-plugin key, so two plugins that both
  use this library never collide. Dedicated indexed tables keep the queue fast as it
  grows instead of bloating `wp_options`.
- **Multisite and environment support.** All persistent state is blog-local: the job
  and failures tables (from `$wpdb->prefix`), the schema-version and recurring-task
  registry options, the worker lock transient, and the cron events. Each blog runs an
  independent queue and workers never serialize across blogs. Compatible with
  persistent object caches, `DISABLE_WP_CRON` and system cron, InnoDB or MyISAM, and
  PHP 8.0 through 8.5.
- **Forward progress under memory pressure.** The memory budget is enforced only
  after at least one job has been processed, so a host whose baseline memory already
  exceeds the ceiling drains the queue one job per run instead of stalling without
  processing anything.
- **No no-progress loopback storm.** The async dispatcher chains another loopback
  request only after a run that made progress and while work remains ready now, so a
  run that processed nothing can never spin an endless chain of no-op requests; the
  WP-Cron watchdog remains the safety net for that case.
- **Poison-job retirement.** A job that fatally crashes the process on every attempt
  (out of memory, timeout, `exit`) is moved to the failures table once it exceeds its
  maximum attempts, instead of being reclaimed and retried forever. A configured
  maximum above 255 is capped to the `TINYINT` `attempts` column ceiling so a
  saturating job is still retired rather than retried indefinitely.
- **Safe bulk inserts.** `dispatch_many()` and `push_many()` split into bounded
  chunks so a large batch can never build a single statement that trips the server's
  `max_allowed_packet` limit and fails as a whole.
- **Resilient reclamation.** The WP-Cron watchdog reclaims stale reservations before
  checking for available work, so a job stranded by a crashed worker is retried even
  when it is the only row left in the queue. Reclamation is throttled to once per
  reserve-timeout window, keeping a full-table scan out of the per-job drain loop.

### Security

- Unserialization is guarded by an `allowed_job_classes` allowlist for
  defense-in-depth. It defaults to `true` (any class) for convenience; restrict it to
  your own job classes in production. A payload that resolves to a class outside the
  list is moved to the failures table rather than executed.

[Unreleased]: https://github.com/wptechnix/wp-background-jobs/compare/v2.0.0...HEAD
[2.0.0]: https://github.com/wptechnix/wp-background-jobs/releases/tag/v2.0.0
[1.0.1]: https://github.com/wptechnix/wp-background-jobs/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/wptechnix/wp-background-jobs/releases/tag/v1.0.0
