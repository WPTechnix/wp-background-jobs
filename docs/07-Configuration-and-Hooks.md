# Configuration and Hooks

## Options

Pass an options array as the third argument to `Background_Jobs::create()`. Every option has a default, so pass only what you want to change.

```php
$jobs = Background_Jobs::create( $wpdb, 'myplugin_job_queue', [
    'driver'          => 'async',
    'max_attempts'    => 3,
    'time_limit'      => 20,
    'memory_factor'   => 0.8,
    'reserve_timeout' => 300,
    'lock_time'       => 300,
    'cron_interval'   => 60,
    'allowed_job_classes' => true,
] );
```

| Option | Type | Default | Description |
| --- | --- | --- | --- |
| `driver` | `'async'` \| `'cron'` \| `'sync'` | `'async'` | How the worker is started. An unrecognised value throws `InvalidArgumentException`. See [How Processing Works](04-How-Processing-Works.md). |
| `max_attempts` | int | `3` | Default attempts before a job is treated as failed. |
| `time_limit` | int (seconds) | `20` | How long a single worker run may spend processing. |
| `memory_factor` | float | `0.8` | Fraction of the PHP memory limit a worker may use before stopping. |
| `reserve_timeout` | int (seconds) | `300` | How long a reservation is held before a stalled job is reclaimed. Floored to 30 seconds. Set this above your longest expected job runtime: a job that runs longer than the reservation can be reclaimed and started again in parallel. |
| `lock_time` | int (seconds) | `300` | How long the worker stampede lock is held. |
| `cron_interval` | int (seconds) | `60` | How often the WP-Cron watchdog runs. Floored to 30 seconds. |
| `allowed_job_classes` | `array` \| `bool` | `true` | Classes allowed when restoring a job from storage. See below. |

## Action hooks

Each hook name is prefixed with your manager key. The examples use the key `myplugin_job_queue`.

| Hook | Arguments | Fires when |
| --- | --- | --- |
| `myplugin_job_queue_job_processing` | `$job` | Just before a job runs. |
| `myplugin_job_queue_job_processed` | `$job` | After a job succeeds and is deleted. |
| `myplugin_job_queue_job_released` | `$job, $exception, $delay` | After a failed job is released for retry. |
| `myplugin_job_queue_job_failed` | `$job, $exception` | After a job exhausts its attempts and is moved to the failures table. |
| `myplugin_job_queue_queue_empty` | `$queue` | When a worker run finds no more work. |

```php
add_action( 'myplugin_job_queue_job_processed', static function ( $job ) {
    // Record a metric, bust a cache, etc.
}, 10, 1 );
```

## Filters

| Filter | Value | Extra arguments |
| --- | --- | --- |
| `myplugin_job_queue_max_attempts` | int | `$job` |
| `myplugin_job_queue_backoff` | int (seconds) | `$attempt, $job` |
| `myplugin_job_queue_time_limit` | int (seconds) | none |
| `myplugin_job_queue_memory_factor` | float | none |
| `myplugin_job_queue_cron_interval` | int (seconds) | none |
| `myplugin_job_queue_loopback_args` | array | none |
| `myplugin_job_queue_loopback_sslverify` | bool | none |

```php
// Give the CLI and cron workers more time on a capable server.
add_filter( 'myplugin_job_queue_time_limit', static fn () => 55 );
```

## Securing unserialization

Jobs are restored with PHP unserialization, guarded by an allowed classes list. The default, `true`, allows any class, which is convenient during development. For defense in depth, restrict it to your own job classes so a tampered row can never instantiate an unexpected object:

```php
Background_Jobs::create( $wpdb, 'myplugin_job_queue', [
    'allowed_job_classes' => [
        Send_Welcome_Email::class,
        Sync_Order_To_Crm::class,
    ],
] );
```

Any payload that resolves to a class outside the list is moved to the failures table rather than executed.

## Advanced wiring

For custom transports, the building blocks are public. `get_queue()`, `get_worker()`, and `get_config()` expose the queue, the worker, and the resolved configuration. `Dispatcher_Interface` defines the contract for starting a worker. You can implement the interface and drive `$jobs->get_worker()->run()` from your own trigger (for example a message from an external queue service) instead of, or alongside, the built-in drivers.

---

← [WP-CLI](06-WP-CLI.md) | [Home](Home.md) →
