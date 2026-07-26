<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Support;

/**
 * A plain value object a job can carry, deliberately not a job itself.
 */
final class Nested_Payload
{
	public string $to = 'someone@example.test';
}
