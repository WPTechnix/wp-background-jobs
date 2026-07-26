<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Mockery;
use WPTechnix\WP_Background_Jobs\Background_Jobs;
use WPTechnix\WP_Background_Jobs\Pending_Dispatch;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

final class Pending_Dispatch_Test extends TestCase
{
	/**
	 * Builds a manager with a stubbed wpdb that allows inserts to succeed.
	 */
	private function make_manager(): Background_Jobs
	{
		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->insert_id = 42;

		$wpdb->shouldReceive('insert')->andReturn(1);

		$wpdb->shouldReceive('prepare')->andReturnUsing(static fn ($query) => $query);
		$wpdb->shouldReceive('query')->andReturn(2);
		$wpdb->shouldReceive('get_var')->andReturn(null);

		// The cron driver keeps the assertions about routing free of the loopback
		// dispatcher's shutdown hook and availability probing.
		return Background_Jobs::create($wpdb, 'test', ['driver' => 'cron']);
	}

	public function test_dispatch_assigns_queue_and_returns_id(): void
	{
		$manager = $this->make_manager();
		$pending = new Pending_Dispatch($manager, 'emails');
		$job = new Succeeding_Job();

		$this->assertSame('default', $job->get_queue());

		$id = $pending->dispatch($job);

		$this->assertSame('emails', $job->get_queue());
		$this->assertSame(42, $id);
	}

	public function test_dispatch_many_assigns_queue_to_all(): void
	{
		$manager = $this->make_manager();
		$pending = new Pending_Dispatch($manager, 'notifications');

		$jobs = [
			new Succeeding_Job(),
			new Succeeding_Job(),
		];

		$count = $pending->dispatch_many($jobs);

		$this->assertSame('notifications', $jobs[0]->get_queue());
		$this->assertSame('notifications', $jobs[1]->get_queue());
		$this->assertSame(2, $count);
	}

	public function test_dispatch_forwards_the_delay(): void
	{
		$captured = null;

		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->insert_id = 1;
		$wpdb->shouldReceive('prepare')->andReturnUsing(static fn ($query) => $query);
		$wpdb->shouldReceive('query')->andReturn(0);
		$wpdb->shouldReceive('get_var')->andReturn(null);
		$wpdb->shouldReceive('insert')->once()->andReturnUsing(
			static function (string $table, array $data) use (&$captured) {
				$captured = $data;

				return 1;
			}
		);

		$manager = Background_Jobs::create($wpdb, 'test', ['driver' => 'cron']);

		(new Pending_Dispatch($manager, 'emails'))->dispatch(new Succeeding_Job(), 300);

		$this->assertSame('emails', $captured['queue']);
		$this->assertEqualsWithDelta(time() + 300, strtotime($captured['available_at'] . ' UTC'), 5);
	}

	public function test_dispatch_many_with_no_jobs_is_a_noop(): void
	{
		$manager = $this->make_manager();

		$this->assertSame(0, (new Pending_Dispatch($manager, 'emails'))->dispatch_many([]));
	}

	/**
	 * Routing is applied to the job objects the caller handed over, so a job
	 * already pointed at another queue is redirected rather than ignored.
	 */
	public function test_dispatch_overrides_a_queue_already_set_on_the_job(): void
	{
		$manager = $this->make_manager();
		$job = (new Succeeding_Job())->on_queue('reports');

		(new Pending_Dispatch($manager, 'emails'))->dispatch($job);

		$this->assertSame('emails', $job->get_queue());
	}

	public function test_dispatch_returns_false_when_manager_fails(): void
	{
		$job = new Succeeding_Job();

		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive('insert')->once()->andReturn(false);

		$failing_manager = Background_Jobs::create($wpdb, 'test', ['driver' => 'cron']);

		$failing_pending = new Pending_Dispatch($failing_manager, 'emails');

		$this->assertFalse($failing_pending->dispatch($job));
	}
}
