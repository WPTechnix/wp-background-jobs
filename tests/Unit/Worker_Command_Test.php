<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Mockery;
use stdClass;
use WPTechnix\WP_Background_Jobs\CLI\Worker_Command;
use WPTechnix\WP_Background_Jobs\Queue;
use WPTechnix\WP_Background_Jobs\Support\Config;
use WPTechnix\WP_Background_Jobs\Support\Serializer;
use WPTechnix\WP_Background_Jobs\Tests\Support\CLI_Recorder;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;
use WPTechnix\WP_Background_Jobs\Worker;

/**
 * @see Worker_Command
 */
final class Worker_Command_Test extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		CLI_Recorder::reset();
		Succeeding_Job::$handled = 0;
	}

	protected function tearDown(): void
	{
		CLI_Recorder::reset();
		parent::tearDown();
	}

	private function make_queue(?callable $customize = null): Queue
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

		if (null !== $customize) {
			$customize($wpdb);
		}

		return new Queue($wpdb, 'wp_test_jobs', 'wp_test_job_failures', new Serializer(true), 300);
	}

	private function make_command(?callable $customize = null): Worker_Command
	{
		$queue = $this->make_queue($customize);

		return new Worker_Command(new Worker($queue, Config::create('test', 'wp_')), $queue);
	}

	private static function job_row(int $id, int $attempts = 1): stdClass
	{
		$row = new stdClass();
		$row->id = (string) $id;
		$row->queue = 'default';
		$row->payload = (new Serializer(true))->serialize(new Succeeding_Job($id));
		$row->attempts = (string) $attempts;

		return $row;
	}

	// ---- register() ----

	public function test_register_namespaces_the_commands_under_the_instance_key(): void
	{
		$queue = $this->make_queue();

		Worker_Command::register('myplugin', new Worker($queue, Config::create('myplugin', 'wp_')), $queue);

		$this->assertCount(1, CLI_Recorder::$commands);
		$this->assertSame('myplugin', CLI_Recorder::$commands[0][0]);
		$this->assertInstanceOf(Worker_Command::class, CLI_Recorder::$commands[0][1]);
	}

	// ---- work() ----

	public function test_work_reports_zero_on_an_empty_queue(): void
	{
		$this->make_command()->work([], []);

		$this->assertSame(['Processed 0 job(s).'], CLI_Recorder::$successes);
	}

	public function test_work_processes_available_jobs(): void
	{
		$command = $this->make_command(static function ($wpdb) {
			// One candidate, then nothing; count() then reports the queue empty.
			$wpdb->shouldReceive('get_var')->andReturn('7', null, '0');
			$wpdb->shouldReceive('query')->andReturn(1);
			$wpdb->shouldReceive('get_row')->andReturn(self::job_row(7));
		});

		$command->work([], []);

		$this->assertSame(1, Succeeding_Job::$handled);
		$this->assertSame(['Processed 1 job(s).'], CLI_Recorder::$successes);
	}

	/**
	 * The drain loop keeps going while a pass made progress and rows remain, so a
	 * backlog larger than one worker run is fully processed rather than needing
	 * the command to be re-invoked.
	 */
	public function test_work_keeps_going_while_a_pass_made_progress(): void
	{
		$command = $this->make_command(static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->andReturn(
				// First run: one job, then no candidate, then count() says 1 left.
				'7',
				null,
				'1',
				// Second run: one more job, then no candidate, then count() says 0.
				'8',
				null,
				'0'
			);
			$wpdb->shouldReceive('query')->andReturn(1);
			$wpdb->shouldReceive('get_row')->andReturn(self::job_row(7), self::job_row(8));
		});

		$command->work([], []);

		$this->assertSame(2, Succeeding_Job::$handled);
		$this->assertSame(['Processed 2 job(s).'], CLI_Recorder::$successes);
	}

	/**
	 * A pass that processed nothing ends the loop, so rows that exist but are not
	 * runnable — reserved elsewhere, or waiting on a backoff — cannot spin the
	 * command forever.
	 */
	public function test_work_stops_when_a_pass_processes_nothing(): void
	{
		$command = $this->make_command(static function ($wpdb) {
			// No candidate is ever available, but count() keeps reporting rows.
			$wpdb->shouldReceive('get_var')->andReturnUsing(
				static fn (string $query) => str_contains($query, 'COUNT') ? '5' : null
			);
		});

		$command->work([], []);

		$this->assertSame(['Processed 0 job(s).'], CLI_Recorder::$successes);
	}

	public function test_work_scopes_to_the_named_queue(): void
	{
		$queries = [];

		$command = $this->make_command(static function ($wpdb) use (&$queries) {
			$wpdb->shouldReceive('get_var')->andReturnUsing(
				static function (string $query) use (&$queries) {
					$queries[] = $query;

					return null;
				}
			);
		});

		$command->work([], ['queue' => 'emails']);

		$this->assertNotEmpty($queries);
		foreach ($queries as $query) {
			$this->assertStringContainsString("queue = 'emails'", $query);
		}
	}

	// ---- status() ----

	public function test_status_reports_pending_and_failed_counts(): void
	{
		$command = $this->make_command(static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->andReturn('12', '3');
		});

		$command->status([], []);

		$this->assertSame(['Pending: 12', 'Failed:  3'], CLI_Recorder::$lines);
	}

	// ---- flush() ----

	public function test_flush_removes_pending_jobs(): void
	{
		$captured = null;

		$command = $this->make_command(static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('query')->once()->andReturnUsing(
				static function (string $query) use (&$captured) {
					$captured = $query;

					return 4;
				}
			);
		});

		$command->flush([], []);

		$this->assertSame(['Removed 4 pending job(s).'], CLI_Recorder::$successes);
		$this->assertStringContainsString('DELETE FROM wp_test_jobs', $captured);
	}

	public function test_flush_removes_failed_jobs_when_asked(): void
	{
		$captured = null;

		$command = $this->make_command(static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('query')->once()->andReturnUsing(
				static function (string $query) use (&$captured) {
					$captured = $query;

					return 2;
				}
			);
		});

		$command->flush([], ['failed' => true]);

		$this->assertSame(['Removed 2 failed job(s).'], CLI_Recorder::$successes);
		$this->assertStringContainsString('DELETE FROM wp_test_job_failures', $captured);
	}

	public function test_flush_scopes_to_the_named_queue(): void
	{
		$captured = null;

		$command = $this->make_command(static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('query')->once()->andReturnUsing(
				static function (string $query) use (&$captured) {
					$captured = $query;

					return 1;
				}
			);
		});

		$command->flush([], ['queue' => 'emails']);

		$this->assertStringContainsString("WHERE queue = 'emails'", $captured);
	}

	// ---- retry() ----

	public function test_retry_reports_the_requeued_count(): void
	{
		$command = $this->make_command(static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn('9');
			$wpdb->shouldReceive('query')->twice()->andReturn(6, 6);
		});

		$command->retry([], []);

		$this->assertSame(['Requeued 6 failed job(s).'], CLI_Recorder::$successes);
	}

	public function test_retry_reports_zero_when_there_is_nothing_to_retry(): void
	{
		$command = $this->make_command(static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn(null);
		});

		$command->retry([], []);

		$this->assertSame(['Requeued 0 failed job(s).'], CLI_Recorder::$successes);
	}

	// ---- failed() ----

	public function test_failed_says_so_when_there_are_no_failures(): void
	{
		$this->make_command()->failed([], []);

		$this->assertSame(['No failed jobs.'], CLI_Recorder::$lines);
		$this->assertSame([], CLI_Recorder::$tables);
	}

	public function test_failed_renders_a_table_of_failures(): void
	{
		$row = new stdClass();
		$row->id = '3';
		$row->queue = 'emails';
		$row->failed_at = '2026-07-13 00:00:00';
		$row->exception = "RuntimeException: boom (#0)\n#0 /app/src/Worker.php(118)\n#1 {main}";

		$command = $this->make_command(static function ($wpdb) use ($row) {
			$wpdb->shouldReceive('get_results')->once()->andReturn([$row]);
		});

		$command->failed([], []);

		$this->assertCount(1, CLI_Recorder::$tables);
		$table = CLI_Recorder::$tables[0];

		$this->assertSame('table', $table['format']);
		$this->assertSame(['id', 'queue', 'failed_at', 'exception'], $table['columns']);
		$this->assertSame(
			[
				'id' => 3,
				'queue' => 'emails',
				'failed_at' => '2026-07-13 00:00:00',
				'exception' => 'RuntimeException: boom (#0)',
			],
			$table['items'][0],
			'Only the exception summary belongs in a table cell, not the whole trace'
		);
	}

	public function test_failed_handles_an_empty_exception_column(): void
	{
		$row = new stdClass();
		$row->id = '4';
		$row->queue = 'default';
		$row->failed_at = '2026-07-13 00:00:00';
		$row->exception = '';

		$command = $this->make_command(static function ($wpdb) use ($row) {
			$wpdb->shouldReceive('get_results')->once()->andReturn([$row]);
		});

		$command->failed([], []);

		$this->assertSame('', CLI_Recorder::$tables[0]['items'][0]['exception']);
	}

	public function test_failed_applies_the_limit_option(): void
	{
		$captured = null;

		$command = $this->make_command(static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('get_results')->once()->andReturnUsing(
				static function (string $query) use (&$captured) {
					$captured = $query;

					return [];
				}
			);
		});

		$command->failed([], ['limit' => '5']);

		$this->assertStringContainsString('LIMIT 5', $captured);
	}

	public function test_failed_scopes_to_the_named_queue(): void
	{
		$captured = null;

		$command = $this->make_command(static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('get_results')->once()->andReturnUsing(
				static function (string $query) use (&$captured) {
					$captured = $query;

					return [];
				}
			);
		});

		$command->failed([], ['queue' => 'emails']);

		$this->assertStringContainsString("WHERE queue = 'emails'", $captured);
	}
}
