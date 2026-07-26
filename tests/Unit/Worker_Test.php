<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Brain\Monkey\Functions;
use RuntimeException;
use WPTechnix\WP_Background_Jobs\Exceptions\Max_Attempts_Exceeded_Exception;
use WPTechnix\WP_Background_Jobs\Support\Config;
use WPTechnix\WP_Background_Jobs\Tests\Support\Fake_Queue;
use WPTechnix\WP_Background_Jobs\Tests\Support\Sleeping_Job;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\Support\Throwing_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;
use WPTechnix\WP_Background_Jobs\Worker;

/**
 * @see Worker
 */
final class Worker_Test extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Succeeding_Job::$handled = 0;
		Sleeping_Job::$handled = 0;
	}

	/** @param array<string, mixed> $options */
	private function config(array $options = []): Config
	{
		return Config::create('test', 'wp_', $options);
	}

	/**
	 * Pins the PHP memory limit so the memory guard is deterministic instead of
	 * depending on whatever the machine running the suite is configured with.
	 */
	private function stub_memory_limit(string $limit): void
	{
		Functions\when('ini_get')->alias(
			static fn (string $option) => 'memory_limit' === $option ? $limit : '0'
		);
	}

	private function pop_from(Fake_Queue $queue): \WPTechnix\WP_Background_Jobs\Contracts\Job_Interface
	{
		$job = $queue->pop();
		$this->assertNotNull($job, 'Test setup expects a job to be available');

		return $job;
	}

	// ---- process() ----

	public function test_process_runs_the_job_and_removes_it(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(5));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertSame(1, Succeeding_Job::$handled);
		$this->assertTrue($queue->is_empty());
	}

	public function test_process_leaves_the_job_queued_when_it_cannot_be_deleted(): void
	{
		$queue = new Fake_Queue();
		$queue->fail_on_delete = true;
		$queue->push(new Succeeding_Job(5));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertSame(1, Succeeding_Job::$handled);
		$this->assertFalse($queue->is_empty(), 'Job should remain in queue when delete fails');
		$this->assertNotContains(
			'test_job_processed',
			$this->fired_action_tags(),
			'The processed hook must not claim success when the row is still queued'
		);
	}

	public function test_process_releases_a_failed_job_below_its_maximum(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(3, 42));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertCount(1, $queue->released);
		$this->assertSame(42, $queue->released[0]['delay']);
		$this->assertCount(0, $queue->failed);
		$this->assertFalse($queue->is_empty());
	}

	public function test_process_fails_a_job_that_reached_its_maximum(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(1));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertCount(1, $queue->failed);
		$this->assertCount(0, $queue->released);
		$this->assertTrue($queue->is_empty());
		$this->assertInstanceOf(RuntimeException::class, $queue->failed[0]['exception']);
		$this->assertSame('boom', $queue->failed[0]['exception']->getMessage());
	}

	/**
	 * A job that fatals the process consumes an attempt at claim time without
	 * ever reaching the catchable failure path, so it can come back with a count
	 * past its maximum. It has to be retired rather than run again.
	 */
	public function test_process_retires_a_job_whose_attempts_overshot_the_maximum(): void
	{
		$queue = new Fake_Queue();
		$queue->push($job = new Succeeding_Job(1));
		$job->set_attempts(4);

		(new Worker($queue, $this->config()))->process($job);

		$this->assertSame(0, Succeeding_Job::$handled, 'Job must not run when overshot');
		$this->assertCount(1, $queue->failed);
		$this->assertInstanceOf(
			Max_Attempts_Exceeded_Exception::class,
			$queue->failed[0]['exception']
		);
		$this->assertContains('test_job_failed', $this->fired_action_tags());
		$this->assertNotContains('test_job_processing', $this->fired_action_tags());
	}

	public function test_process_fires_the_success_hooks_in_order(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$tags = $this->fired_action_tags();
		$this->assertContains('test_job_processing', $tags);
		$this->assertContains('test_job_processed', $tags);
		$this->assertLessThan(
			array_search('test_job_processed', $tags, true),
			array_search('test_job_processing', $tags, true)
		);
	}

	public function test_process_fires_the_failure_hook_with_the_exception(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(1));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$args = $this->fired_action_args('test_job_failed');
		$this->assertNotNull($args);
		$this->assertInstanceOf(RuntimeException::class, $args[1]);
	}

	public function test_process_fires_the_released_hook_with_the_delay(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(3, 42));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$args = $this->fired_action_args('test_job_released');
		$this->assertNotNull($args);
		$this->assertInstanceOf(RuntimeException::class, $args[1]);
		$this->assertSame(42, $args[2]);
	}

	/**
	 * A listener on the processing hook that throws has stopped the job from
	 * starting. Previously the throwable escaped the run entirely and left the
	 * reservation stranded until it timed out; it must be handled as a failed
	 * attempt so the job is retried and the run carries on.
	 */
	public function test_process_treats_a_throwing_processing_listener_as_a_failed_attempt(): void
	{
		$this->throw_on_action('test_job_processing', new RuntimeException('listener exploded'));

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertSame(0, Succeeding_Job::$handled, 'The job never got to run');
		$this->assertCount(1, $queue->released, 'The attempt must be retried');
		$this->assertFalse($queue->is_empty());
	}

	private function throw_on_action(string $tag, \Throwable $exception): void
	{
		$self = $this;

		Functions\when('do_action')->alias(
			static function ($fired, ...$args) use ($self, $tag, $exception) {
				$self->actions[] = [(string) $fired, $args];

				if ($fired === $tag) {
					throw $exception;
				}
			}
		);
	}

	// ---- run() ----

	public function test_run_on_an_empty_queue(): void
	{
		$queue = new Fake_Queue();

		$processed = (new Worker($queue, $this->config()))->run();

		$this->assertSame(0, $processed);
		$this->assertContains('test_queue_empty', $this->fired_action_tags());
	}

	public function test_run_drains_the_queue(): void
	{
		$queue = new Fake_Queue();
		for ($i = 0; $i < 5; $i++) {
			$queue->push(new Succeeding_Job($i));
		}

		$processed = (new Worker($queue, $this->config()))->run();

		$this->assertSame(5, $processed);
		$this->assertSame(5, Succeeding_Job::$handled);
		$this->assertTrue($queue->is_empty());
		$this->assertContains('test_queue_empty', $this->fired_action_tags());
	}

	public function test_run_processes_only_the_named_queue(): void
	{
		$queue = new Fake_Queue();
		$queue->push((new Succeeding_Job(1))->on_queue('emails'));
		$queue->push((new Succeeding_Job(2))->on_queue('emails'));
		$queue->push((new Succeeding_Job(3))->on_queue('default'));

		$processed = (new Worker($queue, $this->config()))->run('emails');

		$this->assertSame(2, $processed);
		$this->assertSame(2, Succeeding_Job::$handled);
		$this->assertSame(1, $queue->count(), 'Default-queue job must remain');
	}

	public function test_run_skips_jobs_that_are_not_due_yet(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1), 3600);

		$this->assertSame(0, (new Worker($queue, $this->config()))->run());
		$this->assertSame(1, $queue->count());
	}

	/**
	 * A worker that crashed left its reservation behind. The queue reclaims stale
	 * reservations on the first pop of a run, so a plain run recovers the job
	 * without the cron watchdog having to intervene.
	 */
	public function test_run_recovers_a_stale_reservation(): void
	{
		$queue = new Fake_Queue();
		$queue->push_stale_reserved(new Succeeding_Job(1));

		$this->assertSame(0, $queue->count_available(), 'Guards the premise of this test');
		$this->assertSame(1, (new Worker($queue, $this->config()))->run());
		$this->assertSame(1, Succeeding_Job::$handled);
	}

	public function test_run_stops_at_the_memory_budget_after_one_job(): void
	{
		$this->stub_memory_limit('1M');

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));
		$queue->push(new Succeeding_Job(2));

		$processed = (new Worker($queue, $this->config()))->run();

		$this->assertSame(1, $processed, 'Memory guard must allow one job before stopping');
		$this->assertSame(1, Succeeding_Job::$handled);
		$this->assertSame(1, $queue->count(), 'Remaining job must stay queued');
	}

	/**
	 * Guarantees forward progress: on a host already over the ceiling the queue
	 * would otherwise never drain and the async dispatcher would keep firing
	 * loopback requests that each process nothing.
	 */
	public function test_run_always_processes_at_least_one_job(): void
	{
		$this->stub_memory_limit('1K');

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->assertSame(1, (new Worker($queue, $this->config()))->run());
	}

	/**
	 * The configured fraction is validated by Config, but the filter bypasses
	 * that. A filter returning zero would put the ceiling at zero and cap every
	 * run at a single job, so the filtered value is clamped too.
	 */
	public function test_run_clamps_a_memory_factor_filter_that_would_stall_it(): void
	{
		$this->stub_memory_limit('1G');
		$this->filters['_memory_factor'] = 0.0;

		$queue = new Fake_Queue();
		for ($i = 0; $i < 3; $i++) {
			$queue->push(new Succeeding_Job($i));
		}

		$this->assertSame(3, (new Worker($queue, $this->config()))->run());
	}

	public function test_run_stops_at_the_time_budget(): void
	{
		$this->filters['_time_limit'] = 1;

		$queue = new Fake_Queue();
		$queue->push(new Sleeping_Job(1_050_000));
		$queue->push(new Sleeping_Job(0));

		$processed = (new Worker($queue, $this->config()))->run();

		$this->assertSame(1, $processed, 'The second job is past the time budget');
		$this->assertSame(1, Sleeping_Job::$handled);
		$this->assertSame(1, $queue->count(), 'Remaining job must stay queued');
	}

	// ---- max_attempts resolution ----

	public function test_max_attempts_uses_the_job_value(): void
	{
		$queue = new Fake_Queue();
		$queue->push($job = new Throwing_Job(5));
		$job->set_attempts(5);

		(new Worker($queue, $this->config()))->process($job);

		$this->assertCount(1, $queue->failed, 'Job with max=5 and 5 attempts should fail');
	}

	public function test_max_attempts_falls_back_to_the_configured_default(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(0, 0));
		$worker = new Worker($queue, $this->config(['max_attempts' => 2]));

		$worker->process($this->pop_from($queue));
		$this->assertCount(0, $queue->failed, 'First failure should be released');

		$worker->process($this->pop_from($queue));
		$this->assertCount(1, $queue->failed, 'Second failure should exhaust attempts');
	}

	public function test_max_attempts_filter_override(): void
	{
		$this->filters['_max_attempts'] = 5;

		$queue = new Fake_Queue();
		$queue->push($job = new Throwing_Job(0));
		$job->set_attempts(4);

		(new Worker($queue, $this->config()))->process($job);

		$this->assertCount(0, $queue->failed, 'Filter override of 5 leaves room at attempt 4');
		$this->assertCount(1, $queue->released);
	}

	/**
	 * The resolved maximum has to stay one below the 255 the TINYINT attempts
	 * column saturates at. At 255 the crash-retirement check in process(), which
	 * needs a count strictly greater than the maximum, could never be reached and
	 * a fatally crashing job would retry forever.
	 *
	 * @return array<string, array{int, int}>
	 */
	public static function max_attempts_clamping_provider(): array
	{
		return [
			'zero clamps to one' => [0, 1],
			'negative clamps to one' => [-10, 1],
			'above the ceiling clamps to 254' => [500, 254],
			'the ceiling itself is 254' => [254, 254],
			'normal value passes through' => [5, 5],
		];
	}

	/** @dataProvider max_attempts_clamping_provider */
	public function test_max_attempts_clamping(int $filter_value, int $expected_max): void
	{
		$this->filters['_max_attempts'] = $filter_value;

		// One attempt below the resolved maximum the job must be retried, and at
		// the maximum it must be retired. Together those pin the exact value.
		$below = new Fake_Queue();
		$below->push($job = new Throwing_Job(0));
		$job->set_attempts($expected_max - 1);
		(new Worker($below, $this->config()))->process($job);

		$at = new Fake_Queue();
		$at->push($job = new Throwing_Job(0));
		$job->set_attempts($expected_max);
		(new Worker($at, $this->config()))->process($job);

		if ($expected_max > 1) {
			$this->assertCount(1, $below->released, "Attempt {$expected_max}-1 must be retried");
			$this->assertCount(0, $below->failed);
		}

		$this->assertCount(1, $at->failed, "Attempt {$expected_max} must be retired");
	}

	/**
	 * Retirement for a job that keeps crashing the process must stay reachable at
	 * the ceiling, which is only true while the ceiling leaves a countable
	 * increment inside the column's range.
	 */
	public function test_crash_retirement_is_reachable_at_the_ceiling(): void
	{
		$this->filters['_max_attempts'] = 254;

		$queue = new Fake_Queue();
		$queue->push($job = new Succeeding_Job(1));
		$job->set_attempts(255);

		(new Worker($queue, $this->config()))->process($job);

		$this->assertSame(0, Succeeding_Job::$handled);
		$this->assertCount(1, $queue->failed);
		$this->assertInstanceOf(
			Max_Attempts_Exceeded_Exception::class,
			$queue->failed[0]['exception']
		);
	}

	// ---- backoff resolution ----

	public function test_backoff_uses_the_job_value(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(3, 42));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertSame(42, $queue->released[0]['delay']);
	}

	public function test_backoff_falls_back_to_the_configured_curve(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(3, -1));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertSame(60, $queue->released[0]['delay']);
	}

	public function test_backoff_filter_override(): void
	{
		$this->filters['_backoff'] = 999;

		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(3, -1));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertSame(999, $queue->released[0]['delay']);
	}

	public function test_backoff_is_never_negative(): void
	{
		$this->filters['_backoff'] = -500;

		$queue = new Fake_Queue();
		$queue->push(new Throwing_Job(3, -1));

		(new Worker($queue, $this->config()))->process($this->pop_from($queue));

		$this->assertSame(0, $queue->released[0]['delay']);
	}
}
