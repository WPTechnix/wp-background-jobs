<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Support;

use Override;
use WPTechnix\WP_Background_Jobs\Job;

/**
 * A job holding an arbitrary value on an untyped property.
 *
 * Used to cover payloads that carry binary data and payloads whose nested class
 * is missing, neither of which PHP rejects at assignment time.
 */
final class Untyped_Payload_Job extends Job
{
	/** @var mixed */
	public $payload = null;

	#[Override]
	public function handle(): void
	{
	}
}
