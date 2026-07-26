<?php
/**
 * Entry point and facade for the background jobs library.
 */

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs;

use InvalidArgumentException;
use stdClass;
use wpdb;
use WPTechnix\WP_Background_Jobs\CLI\Worker_Command;
use WPTechnix\WP_Background_Jobs\Contracts\Dispatcher_Interface;
use WPTechnix\WP_Background_Jobs\Contracts\Job_Interface;
use WPTechnix\WP_Background_Jobs\Dispatchers\Async_Dispatcher;
use WPTechnix\WP_Background_Jobs\Dispatchers\Cron_Dispatcher;
use WPTechnix\WP_Background_Jobs\Dispatchers\Sync_Dispatcher;
use WPTechnix\WP_Background_Jobs\Schema\Installer;
use WPTechnix\WP_Background_Jobs\Support\Config;
use WPTechnix\WP_Background_Jobs\Support\Lock;
use WPTechnix\WP_Background_Jobs\Support\Serializer;

/**
 * Class Background_Jobs.
 *
 * Wires together the queue, worker, installer, and dispatchers for one instance.
 * Create one per plugin with a unique key, call {@see Background_Jobs::install()}
 * on activation and {@see Background_Jobs::boot()} on every request, then
 * dispatch jobs with {@see Background_Jobs::dispatch()}.
 *
 * @phpstan-import-type Config_Options from Config
 */
final class Background_Jobs {

	/**
	 * Manager configuration.
	 */
	private Config $config;

	/**
	 * The database backed queue.
	 */
	private Queue $queue;

	/**
	 * The job worker.
	 */
	private Worker $worker;

	/**
	 * The schema installer.
	 */
	private Installer $installer;

	/**
	 * Active dispatchers.
	 *
	 * @var array<int, Dispatcher_Interface>
	 */
	private array $dispatchers;

	/**
	 * Whether {@see Background_Jobs::boot()} has already run.
	 */
	private bool $booted = false;

	/**
	 * Background_Jobs constructor.
	 *
	 * @param Config                           $config      Manager configuration.
	 * @param Queue                            $queue       The database backed queue.
	 * @param Worker                           $worker      The job worker.
	 * @param Installer                        $installer   The schema installer.
	 * @param array<int, Dispatcher_Interface> $dispatchers Active dispatchers.
	 */
	private function __construct(
		Config $config,
		Queue $queue,
		Worker $worker,
		Installer $installer,
		array $dispatchers,
	) {
		$this->config      = $config;
		$this->queue       = $queue;
		$this->worker      = $worker;
		$this->installer   = $installer;
		$this->dispatchers = $dispatchers;
	}

	/**
	 * Creates a manager instance.
	 *
	 * The table names are resolved once, from the prefix `$wpdb` carries at this
	 * moment, so an instance stays bound to the site it was created for. On
	 * multisite, create the manager after any `switch_to_blog()` call whose
	 * tables it should use.
	 *
	 * @param wpdb   $wpdb    WordPress database object.
	 * @param string $key     Unique instance key. Lowercase letters, numbers and underscores only.
	 * @param array  $options Optional configuration overrides.
	 *
	 * @phpstan-param Config_Options&array{driver?: 'async'|'cron'|'sync'} $options
	 *
	 * @return self The configured manager.
	 */
	public static function create( wpdb $wpdb, string $key, array $options = [] ): self {
		$config     = Config::create( $key, $wpdb->prefix, $options );
		$serializer = new Serializer( $config->get_allowed_job_classes() );

		$queue = new Queue(
			$wpdb,
			$config->get_jobs_table(),
			$config->get_failures_table(),
			$serializer,
			$config->get_reserve_timeout()
		);

		$worker    = new Worker( $queue, $config );
		$installer = new Installer(
			$wpdb,
			$config->get_jobs_table(),
			$config->get_failures_table(),
			$config->get_version_option()
		);

		$dispatchers = self::build_dispatchers( $options['driver'] ?? 'async', $worker, $queue, $config );

		return new self( $config, $queue, $worker, $installer, $dispatchers );
	}

	/**
	 * Creates or upgrades the database tables. Call on plugin activation.
	 */
	public function install(): void {
		$this->installer->install();
	}

	/**
	 * Drops the database tables and removes background triggers.
	 *
	 * Call on plugin uninstall. This drops the tables, unschedules the cron
	 * watchdog, and clears the worker lock so nothing is left behind.
	 */
	public function uninstall(): void {
		$this->installer->uninstall();

		wp_clear_scheduled_hook( $this->config->get_cron_hook() );
		delete_transient( $this->config->get_lock_name() );
	}

	/**
	 * Registers hooks, cron events, and CLI commands. Call on every request.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		foreach ( $this->dispatchers as $dispatcher ) {
			$dispatcher->schedule();
		}

		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}

		Worker_Command::register( $this->config->get_key(), $this->worker, $this->queue );
	}

	/**
	 * Queues a job and requests processing.
	 *
	 * @param Job_Interface $job   The job to dispatch.
	 * @param int           $delay Seconds to wait before the job becomes available.
	 *
	 * @return int|false The new job id, or false on failure.
	 */
	public function dispatch( Job_Interface $job, int $delay = 0 ): int|false {
		$id = $this->queue->push( $job, $delay );

		if ( false === $id ) {
			return false;
		}

		$this->notify_dispatchers( $job->get_queue() );

		return $id;
	}

	/**
	 * Queues many jobs in a single insert and requests processing.
	 *
	 * @param array<int, Job_Interface> $jobs  The jobs to dispatch.
	 * @param int                       $delay Seconds to wait before the jobs become available.
	 *
	 * @return int The number of jobs dispatched.
	 */
	public function dispatch_many( array $jobs, int $delay = 0 ): int {
		$count = $this->queue->push_many( $jobs, $delay );

		if ( $count > 0 ) {
			$this->notify_dispatchers( '' );
		}

		return $count;
	}

	/**
	 * Begins a dispatch chain targeting a specific queue.
	 *
	 * @param string $queue The queue to dispatch onto.
	 *
	 * @return Pending_Dispatch The fluent dispatch helper.
	 */
	public function on( string $queue ): Pending_Dispatch {
		return new Pending_Dispatch( $this, $queue );
	}

	/**
	 * Returns the underlying queue for advanced use.
	 *
	 * @return Queue The queue.
	 */
	public function get_queue(): Queue {
		return $this->queue;
	}

	/**
	 * Returns the worker for advanced use.
	 *
	 * @return Worker The worker.
	 */
	public function get_worker(): Worker {
		return $this->worker;
	}

	/**
	 * Returns the resolved configuration.
	 *
	 * @return Config The configuration.
	 */
	public function get_config(): Config {
		return $this->config;
	}

	/**
	 * Re-queues failed jobs so they are attempted again with a fresh budget.
	 *
	 * Requests processing for the recovered jobs, just like a normal dispatch.
	 *
	 * @param string|null $queue The queue to retry, or null for all queues.
	 *
	 * @return int The number of jobs moved back to the queue.
	 */
	public function retry_failed( ?string $queue = null ): int {
		$count = $this->queue->retry_failed( $queue );

		if ( $count > 0 ) {
			$this->notify_dispatchers( $queue ?? '' );
		}

		return $count;
	}

	/**
	 * Deletes rows from the failures table.
	 *
	 * @param string|null $queue The queue to clear, or null for all queues.
	 *
	 * @return int The number of failed jobs removed.
	 */
	public function purge_failed( ?string $queue = null ): int {
		return $this->queue->purge_failed( $queue );
	}

	/**
	 * Lists recorded failures, newest first.
	 *
	 * @param string|null $queue  The queue to list, or null for all queues.
	 * @param int         $limit  Maximum rows to return.
	 * @param int         $offset Rows to skip for pagination.
	 *
	 * @return array<int, stdClass> The failure rows.
	 */
	public function list_failed( ?string $queue = null, int $limit = 50, int $offset = 0 ): array {
		return $this->queue->list_failed( $queue, $limit, $offset );
	}

	/**
	 * Counts the jobs currently waiting in the queue.
	 *
	 * @param string|null $queue The queue to count, or null for all queues.
	 *
	 * @return int The number of pending jobs.
	 */
	public function count_pending( ?string $queue = null ): int {
		return $this->queue->count( $queue );
	}

	/**
	 * Counts the jobs recorded in the failures table.
	 *
	 * @return int The number of failed jobs.
	 */
	public function count_failed(): int {
		return $this->queue->count_failed();
	}

	/**
	 * Determines whether the queue has no pending jobs.
	 *
	 * @param string|null $queue The queue to check, or null for all queues.
	 *
	 * @return bool True when the queue is empty.
	 */
	public function is_empty( ?string $queue = null ): bool {
		return $this->queue->is_empty( $queue );
	}

	/**
	 * Deletes pending jobs from the queue.
	 *
	 * @param string|null $queue The queue to purge, or null for all queues.
	 *
	 * @return int The number of pending jobs removed.
	 */
	public function purge_pending( ?string $queue = null ): int {
		return $this->queue->purge( $queue );
	}

	/**
	 * Builds the dispatchers for the selected driver.
	 *
	 * An unrecognised driver is rejected rather than quietly treated as `async`,
	 * because silently processing in the background a site that asked for `sync`
	 * is the kind of difference that only shows up much later.
	 *
	 * @param mixed  $driver The driver name: async, cron, or sync.
	 * @param Worker $worker The job worker.
	 * @param Queue  $queue  The queue.
	 * @param Config $config Manager configuration.
	 *
	 * @return array<int, Dispatcher_Interface> The dispatchers.
	 */
	private static function build_dispatchers( mixed $driver, Worker $worker, Queue $queue, Config $config ): array {
		if ( ! in_array( $driver, [ 'async', 'cron', 'sync' ], true ) ) {
			throw new InvalidArgumentException(
				sprintf(
					'Invalid driver %s. Use one of: async, cron, sync.',
					is_string( $driver ) ? sprintf( '"%s"', $driver ) : get_debug_type( $driver )
				)
			);
		}

		if ( 'sync' === $driver ) {
			return [ new Sync_Dispatcher( $worker ) ];
		}

		$lock = new Lock( $config->get_lock_name(), $config->get_lock_time() );

		if ( 'cron' === $driver ) {
			return [ new Cron_Dispatcher( $worker, $queue, $config, $lock ) ];
		}

		return [
			new Async_Dispatcher( $worker, $queue, $config, $lock ),
			new Cron_Dispatcher( $worker, $queue, $config, $lock ),
		];
	}

	/**
	 * Notifies every active dispatcher that new work is available.
	 *
	 * @param string $queue The queue that received work.
	 */
	private function notify_dispatchers( string $queue ): void {
		foreach ( $this->dispatchers as $dispatcher ) {
			$dispatcher->dispatch( $queue );
		}
	}
}
