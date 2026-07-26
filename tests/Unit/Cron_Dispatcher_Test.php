<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Brain\Monkey\Functions;
use WPTechnix\WP_Background_Jobs\Dispatchers\Cron_Dispatcher;
use WPTechnix\WP_Background_Jobs\Support\Config;
use WPTechnix\WP_Background_Jobs\Support\Lock;
use WPTechnix\WP_Background_Jobs\Tests\Support\Fake_Queue;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;
use WPTechnix\WP_Background_Jobs\Worker;

/**
 * @see Cron_Dispatcher
 */
final class Cron_Dispatcher_Test extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Succeeding_Job::$handled = 0;

		$this->spy_on('add_action', true);
		$this->spy_on('add_filter', true);
		$this->spy_on('wp_schedule_event', true);
	}

	/** @param array<string, mixed> $options */
	private function make(Fake_Queue $queue, array $options = []): Cron_Dispatcher
	{
		$config = Config::create('test', 'wp_', $options);
		$worker = new Worker($queue, $config);
		$lock = new Lock($config->get_lock_name(), $config->get_lock_time());

		return new Cron_Dispatcher($worker, $queue, $config, $lock);
	}

	private function hold_the_lock(): void
	{
		Functions\when('get_transient')->alias(
			static fn (string $name) => 'test_worker_lock' === $name ? time() : false
		);
	}

	private function already_scheduled(): void
	{
		Functions\when('wp_next_scheduled')->alias(
			static fn (string $hook) => 'test_cron_worker' === $hook ? time() + 30 : false
		);
	}

	// ---- schedule() ----

	public function test_schedule_registers_the_worker_hook_and_the_interval(): void
	{
		$this->make(new Fake_Queue())->schedule();

		$this->assertCount(1, $this->calls_to_with('add_action', 'test_cron_worker'));
		$this->assertCount(1, $this->calls_to_with('add_filter', 'cron_schedules'));
	}

	public function test_schedule_creates_the_event_when_it_is_missing(): void
	{
		$this->make(new Fake_Queue())->schedule();

		$scheduled = $this->calls_to('wp_schedule_event');
		$this->assertCount(1, $scheduled);
		$this->assertSame('test_cron_interval', $scheduled[0][1]);
		$this->assertSame('test_cron_worker', $scheduled[0][2]);
		$this->assertEqualsWithDelta(time() + 60, $scheduled[0][0], 5);
	}

	public function test_schedule_leaves_an_existing_event_alone(): void
	{
		$this->already_scheduled();

		$this->make(new Fake_Queue())->schedule();

		$this->assertSame([], $this->calls_to('wp_schedule_event'));
	}

	// ---- dispatch() ----

	public function test_dispatch_creates_the_event_when_it_is_missing(): void
	{
		$this->make(new Fake_Queue())->dispatch('');

		$this->assertCount(1, $this->calls_to('wp_schedule_event'));
	}

	public function test_dispatch_leaves_an_existing_event_alone(): void
	{
		$this->already_scheduled();

		$this->make(new Fake_Queue())->dispatch('');

		$this->assertSame([], $this->calls_to('wp_schedule_event'));
	}

	/**
	 * wp_schedule_event() rejects a recurrence WordPress does not know about, so
	 * the custom interval has to be registered even on the path that reaches
	 * scheduling without schedule() having run. A plugin that queues a job before
	 * booting the manager would otherwise silently end up with no watchdog, and
	 * the watchdog is what keeps the queue moving when loopbacks are blocked.
	 */
	public function test_dispatch_registers_the_interval_before_scheduling(): void
	{
		$this->make(new Fake_Queue())->dispatch('');

		$this->assertCount(
			1,
			$this->calls_to_with('add_filter', 'cron_schedules'),
			'The interval must be registered even without a prior schedule() call'
		);
	}

	// ---- register_schedule() ----

	public function test_register_schedule_adds_this_instances_interval(): void
	{
		$schedules = $this->make(new Fake_Queue())->register_schedule([]);

		$this->assertArrayHasKey('test_cron_interval', $schedules);
		$this->assertSame(60, $schedules['test_cron_interval']['interval']);
		$this->assertStringContainsString('test', $schedules['test_cron_interval']['display']);
	}

	public function test_register_schedule_preserves_existing_schedules(): void
	{
		$existing = ['hourly' => ['interval' => 3600, 'display' => 'Once Hourly']];

		$schedules = $this->make(new Fake_Queue())->register_schedule($existing);

		$this->assertSame($existing['hourly'], $schedules['hourly']);
	}

	/** @return array<string, array{int, int}> */
	public static function interval_provider(): array
	{
		return [
			'default' => [60, 60],
			'below the floor is raised' => [5, 30],
			'zero is raised' => [0, 30],
			'negative is raised' => [-100, 30],
			'above the floor passes through' => [600, 600],
		];
	}

	/** @dataProvider interval_provider */
	public function test_interval_is_bounded(int $configured, int $expected): void
	{
		$schedules = $this->make(new Fake_Queue(), ['cron_interval' => $configured])->register_schedule([]);

		$this->assertSame($expected, $schedules['test_cron_interval']['interval']);
	}

	public function test_interval_filter_override(): void
	{
		$this->filters['_cron_interval'] = 120;

		$schedules = $this->make(new Fake_Queue())->register_schedule([]);

		$this->assertSame(120, $schedules['test_cron_interval']['interval']);
	}

	public function test_interval_filter_cannot_go_below_the_floor(): void
	{
		$this->filters['_cron_interval'] = 1;

		$schedules = $this->make(new Fake_Queue())->register_schedule([]);

		$this->assertSame(30, $schedules['test_cron_interval']['interval']);
	}

	// ---- run_worker() ----

	public function test_run_worker_drains_the_queue(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));
		$queue->push(new Succeeding_Job(2));

		$this->make($queue)->run_worker();

		$this->assertSame(2, Succeeding_Job::$handled);
		$this->assertTrue($queue->is_empty());
	}

	public function test_run_worker_does_nothing_on_an_empty_queue(): void
	{
		$queue = new Fake_Queue();

		$this->make($queue)->run_worker();

		$this->assertSame(0, Succeeding_Job::$handled);
		$this->assertGreaterThan(0, $queue->reclaim_calls, 'Reclaim runs before the availability check');
	}

	public function test_run_worker_does_nothing_when_only_delayed_work_remains(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1), 3600);

		$this->make($queue)->run_worker();

		$this->assertSame(0, Succeeding_Job::$handled);
		$this->assertSame(1, $queue->count());
	}

	public function test_run_worker_does_not_run_when_another_worker_holds_the_lock(): void
	{
		$this->hold_the_lock();

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->run_worker();

		$this->assertSame(0, Succeeding_Job::$handled, 'Worker must not run when lock is held');
	}

	public function test_run_worker_releases_the_lock_when_the_run_finishes(): void
	{
		$this->spy_on('delete_transient', true);

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->run_worker();

		$this->assertSame([['test_worker_lock']], $this->calls_to('delete_transient'));
	}

	/**
	 * A job stranded by a crashed worker is the one case the loopback cannot
	 * recover: there is no available work for it to detect. The watchdog reclaims
	 * before checking, so the job is retried even when it is the only row left.
	 */
	public function test_run_worker_reclaims_a_stale_reservation_before_checking_for_work(): void
	{
		$queue = new Fake_Queue();
		$queue->push_stale_reserved(new Succeeding_Job(1));

		$this->assertSame(0, $queue->count_available(), 'Guards the premise of this test');

		$this->make($queue)->run_worker();

		$this->assertSame(1, Succeeding_Job::$handled, 'Stale reservation must be reclaimed and processed');
		$this->assertTrue($queue->is_empty());
	}
}
