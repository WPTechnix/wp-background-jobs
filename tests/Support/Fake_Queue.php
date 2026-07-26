<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Support;

use Override;
use Throwable;
use WPTechnix\WP_Background_Jobs\Contracts\Job_Interface;
use WPTechnix\WP_Background_Jobs\Contracts\Queue_Interface;

/**
 * In-memory stand-in for {@see \WPTechnix\WP_Background_Jobs\Queue}.
 *
 * Mirrors the behaviours the worker and dispatchers depend on, including the
 * real queue's throttled reclaim inside pop(): a fake that never reclaims would
 * let tests pass while stale reservations went unrecovered in production.
 */
class Fake_Queue implements Queue_Interface
{
	/**
	 * Pending jobs keyed by id.
	 *
	 * @var array<int, array{job: Job_Interface, available: int, reserved: int|null}>
	 */
	private array $jobs = [];

	private int $reserve_timeout = 300;

	private int $last_reclaim_at = 0;

	public int $reclaim_calls = 0;

	/**
	 * @var list<array{job: Job_Interface, exception: Throwable}>
	 */
	public array $failed = [];

	/**
	 * @var list<array{id: int, delay: int}>
	 */
	public array $released = [];

	public bool $fail_on_delete = false;

	private int $next_id = 1;

	#[Override]
	public function push(Job_Interface $job, int $delay = 0): int|false
	{
		$id = $this->next_id++;
		$job->set_id($id);
		$this->jobs[$id] = ['job' => $job, 'available' => time() + max(0, $delay), 'reserved' => null];

		return $id;
	}

	public function push_stale_reserved(Job_Interface $job): int
	{
		$id = (int) $this->push($job);
		$this->jobs[$id]['reserved'] = time() - ($this->reserve_timeout + 60);

		return $id;
	}

	#[Override]
	public function push_many(array $jobs, int $delay = 0): int
	{
		$count = 0;
		foreach ($jobs as $job) {
			if (false !== $this->push($job, $delay)) {
				$count++;
			}
		}

		return $count;
	}

	#[Override]
	public function pop(?string $queue = null): ?Job_Interface
	{
		// Matches Queue::pop(), which reclaims once per reserve window before
		// looking for work so a run recovers reservations a crashed worker left.
		if (time() - $this->last_reclaim_at >= $this->reserve_timeout) {
			$this->reclaim($queue);
			$this->last_reclaim_at = time();
		}

		$now = time();
		foreach ($this->jobs as $id => $entry) {
			if (null !== $entry['reserved'] || $entry['available'] > $now) {
				continue;
			}
			if (null !== $queue && $entry['job']->get_queue() !== $queue) {
				continue;
			}

			$job = $entry['job'];
			$job->set_attempts($job->get_attempts() + 1);
			$this->jobs[$id]['reserved'] = $now;

			return $job;
		}

		return null;
	}

	#[Override]
	public function delete(Job_Interface $job): bool
	{
		if ($this->fail_on_delete) {
			return false;
		}

		$id = $job->get_id();
		if (null === $id || ! isset($this->jobs[$id])) {
			return false;
		}

		unset($this->jobs[$id]);

		return true;
	}

	#[Override]
	public function release(Job_Interface $job, int $delay = 0): bool
	{
		$id = $job->get_id();
		if (null === $id || ! isset($this->jobs[$id])) {
			return false;
		}

		$this->jobs[$id]['job'] = $job;
		$this->jobs[$id]['available'] = time() + $delay;
		$this->jobs[$id]['reserved'] = null;
		$this->released[] = ['id' => $id, 'delay' => $delay];

		return true;
	}

	#[Override]
	public function reclaim(?string $queue = null): int
	{
		$this->reclaim_calls++;

		$now = time();
		$count = 0;
		foreach ($this->jobs as $id => $entry) {
			if (null === $entry['reserved'] || $entry['reserved'] > $now - $this->reserve_timeout) {
				continue;
			}
			if (null !== $queue && $entry['job']->get_queue() !== $queue) {
				continue;
			}

			$this->jobs[$id]['reserved'] = null;
			$count++;
		}

		return $count;
	}

	#[Override]
	public function fail(Job_Interface $job, Throwable $exception): bool
	{
		$id = $job->get_id();
		if (null !== $id) {
			unset($this->jobs[$id]);
		}

		$this->failed[] = ['job' => $job, 'exception' => $exception];

		return true;
	}

	#[Override]
	public function count(?string $queue = null): int
	{
		if (null === $queue) {
			return count($this->jobs);
		}

		$total = 0;
		foreach ($this->jobs as $entry) {
			if ($entry['job']->get_queue() === $queue) {
				$total++;
			}
		}

		return $total;
	}

	#[Override]
	public function count_available(?string $queue = null): int
	{
		$now = time();
		$total = 0;
		foreach ($this->jobs as $entry) {
			if (null !== $entry['reserved'] || $entry['available'] > $now) {
				continue;
			}
			if (null !== $queue && $entry['job']->get_queue() !== $queue) {
				continue;
			}
			$total++;
		}

		return $total;
	}

	#[Override]
	public function is_empty(?string $queue = null): bool
	{
		return 0 === $this->count($queue);
	}

	#[Override]
	public function purge(?string $queue = null): int
	{
		if (null === $queue) {
			$removed = count($this->jobs);
			$this->jobs = [];

			return $removed;
		}

		$removed = 0;
		foreach ($this->jobs as $id => $entry) {
			if ($entry['job']->get_queue() === $queue) {
				unset($this->jobs[$id]);
				$removed++;
			}
		}

		return $removed;
	}
}
