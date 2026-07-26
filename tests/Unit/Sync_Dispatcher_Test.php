<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use WPTechnix\WP_Background_Jobs\Dispatchers\Sync_Dispatcher;
use WPTechnix\WP_Background_Jobs\Support\Config;
use WPTechnix\WP_Background_Jobs\Tests\Support\Fake_Queue;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;
use WPTechnix\WP_Background_Jobs\Worker;

/**
 * @see Sync_Dispatcher
 */
final class Sync_Dispatcher_Test extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Succeeding_Job::$handled = 0;
	}

	private function make(Fake_Queue $queue): Sync_Dispatcher
	{
		return new Sync_Dispatcher(new Worker($queue, Config::create('test', 'wp_')));
	}

	public function test_schedule_registers_nothing(): void
	{
		$this->spy_on('add_action', true);
		$this->spy_on('add_filter', true);

		$this->make(new Fake_Queue())->schedule();

		$this->assertSame([], $this->calls_to('add_action'));
		$this->assertSame([], $this->calls_to('add_filter'));
	}

	public function test_dispatch_processes_the_queue_inline(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->dispatch('');

		$this->assertSame(1, Succeeding_Job::$handled);
		$this->assertTrue($queue->is_empty());
	}

	/**
	 * The background dispatchers treat the queue name as advisory and drain
	 * everything. This one has to match them, or a queue nothing is being
	 * dispatched to would never be processed at all under the sync driver, and
	 * behaviour would differ between a test run and production.
	 */
	public function test_dispatch_drains_every_queue_not_just_the_named_one(): void
	{
		$queue = new Fake_Queue();
		$queue->push((new Succeeding_Job(1))->on_queue('emails'));
		$queue->push((new Succeeding_Job(2))->on_queue('reports'));
		$queue->push((new Succeeding_Job(3))->on_queue('default'));

		$this->make($queue)->dispatch('emails');

		$this->assertSame(3, Succeeding_Job::$handled);
		$this->assertTrue($queue->is_empty(), 'No queue may be left to starve');
	}

	public function test_dispatch_retries_a_failing_job_rather_than_losing_it(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new \WPTechnix\WP_Background_Jobs\Tests\Support\Throwing_Job(3, 60));

		$this->make($queue)->dispatch('');

		$this->assertCount(1, $queue->released);
		$this->assertSame(1, $queue->count());
	}

	public function test_dispatch_on_an_empty_queue_is_harmless(): void
	{
		$queue = new Fake_Queue();

		$this->make($queue)->dispatch('');

		$this->assertSame(0, Succeeding_Job::$handled);
		$this->assertContains('test_queue_empty', $this->fired_action_tags());
	}
}
