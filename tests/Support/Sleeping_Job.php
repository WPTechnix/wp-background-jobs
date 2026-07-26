<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Support;

use Override;
use WPTechnix\WP_Background_Jobs\Job;

/**
 * A job that burns wall-clock time, used to exercise the worker's time budget.
 *
 * The budget is only checked between jobs, so covering it needs a job that
 * actually takes time rather than a stubbed clock.
 */
final class Sleeping_Job extends Job
{
	public static int $handled = 0;

	public int $microseconds;

	public function __construct(int $microseconds = 0)
	{
		$this->microseconds = $microseconds;
	}

	#[Override]
	public function handle(): void
	{
		self::$handled++;

		if ($this->microseconds > 0) {
			usleep($this->microseconds);
		}
	}
}
