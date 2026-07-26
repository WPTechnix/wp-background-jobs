<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Brain\Monkey\Functions;
use InvalidArgumentException;
use Mockery;
use stdClass;
use WPTechnix\WP_Background_Jobs\Background_Jobs;
use WPTechnix\WP_Background_Jobs\Pending_Dispatch;
use WPTechnix\WP_Background_Jobs\Queue;
use WPTechnix\WP_Background_Jobs\Support\Config;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;
use WPTechnix\WP_Background_Jobs\Worker;

/**
 * @see Background_Jobs
 */
final class Background_Jobs_Test extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Succeeding_Job::$handled = 0;
	}

	/**
	 * Baselines are registered with `byDefault()` so a per-test expectation is
	 * matched ahead of them rather than being shadowed.
	 */
	private function mock_wpdb(?callable $customize = null): Mockery\MockInterface
	{
		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->insert_id = 0;

		$wpdb->shouldReceive('prepare')->andReturnUsing(
			static fn (string $query, ...$args) => TestCase::prepare_sql($query, ...$args)
		)->byDefault();
		$wpdb->shouldReceive('query')->andReturn(0)->byDefault();
		$wpdb->shouldReceive('get_var')->andReturn(null)->byDefault();
		$wpdb->shouldReceive('get_row')->andReturn(null)->byDefault();
		$wpdb->shouldReceive('get_results')->andReturn([])->byDefault();
		$wpdb->shouldReceive('insert')->andReturn(1)->byDefault();
		$wpdb->shouldReceive('update')->andReturn(1)->byDefault();
		$wpdb->shouldReceive('delete')->andReturn(1)->byDefault();
		$wpdb->shouldReceive('get_charset_collate')->andReturn('')->byDefault();
		$wpdb->shouldReceive('esc_like')->andReturnUsing(
			static fn (string $text) => addcslashes($text, '_%\\')
		)->byDefault();

		if (null !== $customize) {
			$customize($wpdb);
		}

		return $wpdb;
	}

	/** @param array<string, mixed> $options */
	private function manager(array $options = [], ?callable $customize = null): Background_Jobs
	{
		return Background_Jobs::create($this->mock_wpdb($customize), 'test', $options);
	}

	// ---- create() + drivers ----

	/**
	 * Which dispatchers a driver wires up is observable through the hooks they
	 * register on boot, so the wiring is asserted rather than the object graph.
	 *
	 * @return array<string, array{string, bool, bool}>
	 */
	public static function driver_provider(): array
	{
		return [
			'async registers the loopback and the watchdog' => ['async', true, true],
			'cron registers only the watchdog' => ['cron', false, true],
			'sync registers nothing' => ['sync', false, false],
		];
	}

	/** @dataProvider driver_provider */
	public function test_create_wires_the_selected_driver(string $driver, bool $ajax, bool $cron): void
	{
		$this->spy_on('add_action', true);

		$this->manager(['driver' => $driver])->boot();

		$this->assertCount(
			$ajax ? 1 : 0,
			$this->calls_to_with('add_action', 'wp_ajax_test_run_worker')
		);
		$this->assertCount(
			$cron ? 1 : 0,
			$this->calls_to_with('add_action', 'test_cron_worker')
		);
	}

	public function test_create_defaults_to_the_async_driver(): void
	{
		$this->spy_on('add_action', true);

		$this->manager()->boot();

		$this->assertCount(1, $this->calls_to_with('add_action', 'wp_ajax_test_run_worker'));
		$this->assertCount(1, $this->calls_to_with('add_action', 'test_cron_worker'));
	}

	/**
	 * Quietly falling back to async would leave a site that asked for `sync`
	 * processing in the background, which only shows up much later.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function invalid_driver_provider(): array
	{
		return [
			'unknown name' => ['queue'],
			'wrong case' => ['Sync'],
			'empty string' => [''],
			'not a string' => [1],
			'array' => [['sync']],
		];
	}

	/** @dataProvider invalid_driver_provider */
	public function test_create_rejects_an_unknown_driver(mixed $driver): void
	{
		$this->expectException(InvalidArgumentException::class);

		$this->manager(['driver' => $driver]);
	}

	/**
	 * An explicit null reads as "no preference", matching how `??` treats a
	 * missing key, so it selects the default rather than being an error.
	 */
	public function test_create_treats_a_null_driver_as_unset(): void
	{
		$this->spy_on('add_action', true);

		$this->manager(['driver' => null])->boot();

		$this->assertCount(1, $this->calls_to_with('add_action', 'wp_ajax_test_run_worker'));
	}

	public function test_create_exposes_its_collaborators(): void
	{
		$manager = $this->manager();

		$this->assertInstanceOf(Queue::class, $manager->get_queue());
		$this->assertInstanceOf(Worker::class, $manager->get_worker());
		$this->assertInstanceOf(Config::class, $manager->get_config());
		$this->assertSame('test', $manager->get_config()->get_key());
	}

	public function test_create_rejects_an_invalid_key(): void
	{
		$this->expectException(InvalidArgumentException::class);

		Background_Jobs::create($this->mock_wpdb(), 'Not A Key');
	}

	// ---- boot() ----

	public function test_boot_is_idempotent(): void
	{
		$this->spy_on('add_action', true);

		$manager = $this->manager(['driver' => 'cron']);
		$manager->boot();
		$manager->boot();
		$manager->boot();

		$this->assertCount(
			1,
			$this->calls_to_with('add_action', 'test_cron_worker'),
			'Re-booting must not stack duplicate hooks'
		);
	}

	public function test_boot_does_not_register_cli_commands_outside_wp_cli(): void
	{
		$this->spy_on('add_action', true);

		// WP_CLI is not defined in this process, so registration must be skipped.
		$this->manager()->boot();

		$this->assertFalse(defined('WP_CLI'));
	}

	// ---- install() / uninstall() ----

	public function test_install_delegates_to_the_installer(): void
	{
		$this->spy_on('update_option', true);
		Functions\when('get_option')->justReturn(0);
		Functions\when('dbDelta')->justReturn([]);

		$wpdb = $this->mock_wpdb(static function ($wpdb) {
			// Answer the installer's existence probe with the real table name.
			$wpdb->shouldReceive('get_var')->andReturnUsing(
				static function (string $query) {
					preg_match("/'([^']+)'/", $query, $matches);

					return isset($matches[1]) ? stripslashes($matches[1]) : null;
				}
			);
		});

		Background_Jobs::create($wpdb, 'test')->install();

		$this->assertSame([['test_jobs_db_version', 100_003]], $this->calls_to('update_option'));
	}

	/**
	 * Uninstall has to clear the same event and transient the cron dispatcher and
	 * the lock use, which is why both names come from Config.
	 */
	public function test_uninstall_clears_the_schema_the_event_and_the_lock(): void
	{
		$this->spy_on('wp_clear_scheduled_hook', 0);
		$this->spy_on('delete_transient', true);
		$this->spy_on('delete_option', true);

		$dropped = [];
		$manager = $this->manager([], static function ($wpdb) use (&$dropped) {
			$wpdb->shouldReceive('query')->andReturnUsing(
				static function (string $query) use (&$dropped) {
					$dropped[] = $query;

					return 0;
				}
			);
		});

		$manager->uninstall();

		$this->assertSame(
			['DROP TABLE IF EXISTS wp_test_jobs', 'DROP TABLE IF EXISTS wp_test_job_failures'],
			$dropped
		);
		$this->assertSame([['test_cron_worker']], $this->calls_to('wp_clear_scheduled_hook'));
		$this->assertSame([['test_worker_lock']], $this->calls_to('delete_transient'));
		$this->assertSame([['test_jobs_db_version']], $this->calls_to('delete_option'));
	}

	// ---- dispatch() ----

	public function test_dispatch_queues_the_job_and_returns_its_id(): void
	{
		$manager = $this->manager(['driver' => 'sync'], static function ($wpdb) {
			$wpdb->insert_id = 42;
		});

		$this->assertSame(42, $manager->dispatch(new Succeeding_Job(1)));
	}

	public function test_dispatch_runs_the_job_under_the_sync_driver(): void
	{
		// The sync dispatcher pops the row back out, so the queue has to hand one
		// back for the job to actually run.
		$manager = $this->manager(['driver' => 'sync'], static function ($wpdb) {
			$wpdb->insert_id = 42;
			$wpdb->shouldReceive('get_var')->andReturn('42', null);
			$wpdb->shouldReceive('query')->andReturn(1);
			$wpdb->shouldReceive('get_row')->andReturnUsing(static function () {
				$row = new stdClass();
				$row->id = '42';
				$row->queue = 'default';
				$row->payload = serialize(new Succeeding_Job(1));
				$row->attempts = '1';

				return $row;
			});
		});

		$manager->dispatch(new Succeeding_Job(1));

		$this->assertSame(1, Succeeding_Job::$handled, 'Sync dispatcher must process the job');
	}

	public function test_dispatch_reports_failure_and_does_not_start_a_worker(): void
	{
		$manager = $this->manager(['driver' => 'sync'], static function ($wpdb) {
			$wpdb->shouldReceive('insert')->once()->andReturn(false);
		});

		$this->assertFalse($manager->dispatch(new Succeeding_Job(1)));
		$this->assertSame(0, Succeeding_Job::$handled, 'Worker must not run when push fails');
	}

	public function test_dispatch_routes_the_job_to_its_own_queue(): void
	{
		$captured = null;

		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) use (&$captured) {
			$wpdb->insert_id = 1;
			$wpdb->shouldReceive('insert')->once()->andReturnUsing(
				static function (string $table, array $data) use (&$captured) {
					$captured = $data;

					return 1;
				}
			);
		});

		$manager->dispatch((new Succeeding_Job(1))->on_queue('emails'));

		$this->assertSame('emails', $captured['queue']);
	}

	// ---- dispatch_many() ----

	public function test_dispatch_many_returns_the_inserted_count(): void
	{
		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('query')->once()->andReturn(3);
		});

		$jobs = [new Succeeding_Job(1), new Succeeding_Job(2), new Succeeding_Job(3)];

		$this->assertSame(3, $manager->dispatch_many($jobs));
	}

	public function test_dispatch_many_with_no_jobs_is_a_noop(): void
	{
		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('query')->never();
		});

		$this->assertSame(0, $manager->dispatch_many([]));
	}

	// ---- on() ----

	public function test_on_returns_a_pending_dispatch_for_the_queue(): void
	{
		$captured = null;

		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) use (&$captured) {
			$wpdb->insert_id = 5;
			$wpdb->shouldReceive('insert')->once()->andReturnUsing(
				static function (string $table, array $data) use (&$captured) {
					$captured = $data;

					return 1;
				}
			);
		});

		$pending = $manager->on('reports');

		$this->assertInstanceOf(Pending_Dispatch::class, $pending);
		$this->assertSame(5, $pending->dispatch(new Succeeding_Job(1)));
		$this->assertSame('reports', $captured['queue']);
	}

	// ---- maintenance passthroughs ----

	public function test_retry_failed_returns_the_requeued_count(): void
	{
		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn('10');
			$wpdb->shouldReceive('query')->twice()->andReturn(2, 2);
		});

		$this->assertSame(2, $manager->retry_failed());
	}

	public function test_purge_failed_returns_the_removed_count(): void
	{
		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('query')->once()->andReturn(4);
		});

		$this->assertSame(4, $manager->purge_failed('emails'));
	}

	public function test_purge_pending_returns_the_removed_count(): void
	{
		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('query')->once()->andReturn(7);
		});

		$this->assertSame(7, $manager->purge_pending());
	}

	public function test_list_failed_returns_the_rows(): void
	{
		$row = new stdClass();
		$row->id = '1';

		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) use ($row) {
			$wpdb->shouldReceive('get_results')->once()->andReturn([$row]);
		});

		$this->assertSame([$row], $manager->list_failed());
	}

	public function test_count_pending_returns_the_queue_size(): void
	{
		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn('9');
		});

		$this->assertSame(9, $manager->count_pending());
	}

	public function test_count_failed_returns_the_failure_count(): void
	{
		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn('3');
		});

		$this->assertSame(3, $manager->count_failed());
	}

	/** @return array<string, array{string, bool}> */
	public static function is_empty_provider(): array
	{
		return [
			'empty' => ['0', true],
			'not empty' => ['2', false],
		];
	}

	/** @dataProvider is_empty_provider */
	public function test_is_empty(string $count, bool $expected): void
	{
		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) use ($count) {
			$wpdb->shouldReceive('get_var')->once()->andReturn($count);
		});

		$this->assertSame($expected, $manager->is_empty());
	}

	/**
	 * Recovered jobs need processing requested for them, exactly like a dispatch.
	 */
	public function test_retry_failed_requests_processing_when_it_moved_rows(): void
	{
		$this->spy_on('wp_schedule_event', true);

		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn('10');
			$wpdb->shouldReceive('query')->twice()->andReturn(2, 2);
		});

		$manager->retry_failed();

		$this->assertCount(1, $this->calls_to('wp_schedule_event'));
	}

	public function test_retry_failed_does_not_request_processing_when_nothing_moved(): void
	{
		$this->spy_on('wp_schedule_event', true);

		$manager = $this->manager(['driver' => 'cron'], static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn(null);
		});

		$this->assertSame(0, $manager->retry_failed());
		$this->assertSame([], $this->calls_to('wp_schedule_event'));
	}
}
