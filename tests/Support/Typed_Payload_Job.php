<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Support;

use Override;
use WPTechnix\WP_Background_Jobs\Job;

/**
 * A job holding a nested value object on a typed property.
 *
 * Unserializing this with an allow list that omits {@see Nested_Payload} makes
 * PHP throw a TypeError while assigning the restored `__PHP_Incomplete_Class`.
 */
final class Typed_Payload_Job extends Job
{
	public ?Nested_Payload $payload = null;

	#[Override]
	public function handle(): void
	{
	}
}
