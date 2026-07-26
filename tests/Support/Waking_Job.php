<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Support;

use Override;
use RuntimeException;
use WPTechnix\WP_Background_Jobs\Job;

/**
 * A job whose __wakeup() throws, so unserializing it raises from inside PHP.
 */
final class Waking_Job extends Job
{
	#[Override]
	public function handle(): void
	{
	}

	public function __wakeup(): void
	{
		throw new RuntimeException('wakeup failed');
	}
}
