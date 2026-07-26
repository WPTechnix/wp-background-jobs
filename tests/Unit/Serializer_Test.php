<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use stdClass;
use WPTechnix\WP_Background_Jobs\Contracts\Job_Interface;
use WPTechnix\WP_Background_Jobs\Support\Serializer;
use WPTechnix\WP_Background_Jobs\Tests\Support\Nested_Payload;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\Support\Throwing_Job;
use WPTechnix\WP_Background_Jobs\Tests\Support\Typed_Payload_Job;
use WPTechnix\WP_Background_Jobs\Tests\Support\Untyped_Payload_Job;
use WPTechnix\WP_Background_Jobs\Tests\Support\Waking_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

/**
 * @see Serializer
 */
final class Serializer_Test extends TestCase
{
	public function test_round_trip(): void
	{
		$serializer = new Serializer(true);
		$restored = $serializer->unserialize($serializer->serialize(new Succeeding_Job(99)));

		$this->assertInstanceOf(Succeeding_Job::class, $restored);
		$this->assertSame(99, $restored->value);
	}

	public function test_round_trip_preserves_the_queue_routing(): void
	{
		$serializer = new Serializer(true);
		$restored = $serializer->unserialize(
			$serializer->serialize((new Succeeding_Job(1))->on_queue('emails'))
		);

		$this->assertInstanceOf(Job_Interface::class, $restored);
		$this->assertSame('emails', $restored->get_queue());
	}

	/**
	 * PHP's serialize() emits raw bytes for a property holding non UTF-8 data, so
	 * the payload column has to be binary for this to survive a round trip.
	 */
	public function test_round_trip_preserves_binary_property_data(): void
	{
		$serializer = new Serializer(true);
		$job = new Untyped_Payload_Job();
		$job->payload = "\xB1\x9F\xFE\x00binary";

		$payload = $serializer->serialize($job);
		$this->assertFalse(mb_check_encoding($payload, 'UTF-8'), 'Guards the premise of this test');

		$restored = $serializer->unserialize($payload);
		$this->assertInstanceOf(Untyped_Payload_Job::class, $restored);
		$this->assertSame("\xB1\x9F\xFE\x00binary", $restored->payload);
	}

	/** @return array<string, array{string}> */
	public static function unserialize_edge_provider(): array
	{
		return [
			'empty string' => [''],
			'non-job object' => [serialize(new stdClass())],
			'corrupted payload' => ['not-serialized'],
			'scalar payload' => [serialize('just a string')],
			'null payload' => [serialize(null)],
			'array payload' => [serialize(['not' => 'a job'])],
			'unknown job class' => ['O:19:"Class_That_Went_Away":0:{}'],
		];
	}

	/** @dataProvider unserialize_edge_provider */
	public function test_unserialize_edge_cases(string $payload): void
	{
		$this->assertNull((new Serializer(true))->unserialize($payload));
	}

	public function test_disallowed_class_returns_null(): void
	{
		$payload = (new Serializer(true))->serialize(new Succeeding_Job(1));
		$restricted = new Serializer([Throwing_Job::class]);

		$this->assertNull($restricted->unserialize($payload));
	}

	public function test_allowed_classes_array_accepts_matching_class(): void
	{
		$serializer = new Serializer([Succeeding_Job::class]);

		$payload = $serializer->serialize(new Succeeding_Job(5));
		$restored = $serializer->unserialize($payload);

		$this->assertInstanceOf(Succeeding_Job::class, $restored);
		$this->assertSame(5, $restored->value);
	}

	public function test_empty_allowed_classes(): void
	{
		$serializer = new Serializer(false);

		$payload = $serializer->serialize(new Succeeding_Job(1));

		$this->assertNull($serializer->unserialize($payload));
	}

	/**
	 * Restoring a disallowed nested class produces a `__PHP_Incomplete_Class`,
	 * and assigning that to a typed property is a TypeError thrown from inside
	 * unserialize(). Left uncaught it escaped Queue::pop() and killed the whole
	 * worker run, and because the row stayed reserved every later run died on it
	 * too. It has to come back as an unusable payload instead.
	 */
	public function test_unserialize_returns_null_when_a_nested_class_breaks_a_typed_property(): void
	{
		$job = new Typed_Payload_Job();
		$job->payload = new Nested_Payload();

		$payload = (new Serializer(true))->serialize($job);
		$restricted = new Serializer([Typed_Payload_Job::class]);

		$this->assertNull($restricted->unserialize($payload));
	}

	/**
	 * The same guarantee for a job whose __wakeup() throws.
	 */
	public function test_unserialize_returns_null_when_wakeup_throws(): void
	{
		$serializer = new Serializer(true);

		$this->assertNull($serializer->unserialize($serializer->serialize(new Waking_Job())));
	}

	/**
	 * A disallowed nested class on an untyped property cannot be detected here,
	 * so the job restores intact and fails later inside handle(), where the
	 * worker's retry and failure handling covers it. Pinned so the difference
	 * between the two cases stays deliberate.
	 */
	public function test_unserialize_restores_a_job_whose_untyped_property_is_incomplete(): void
	{
		$job = new Untyped_Payload_Job();
		$job->payload = new Nested_Payload();

		$serialized = (new Serializer(true))->serialize($job);
		$restored = (new Serializer([Untyped_Payload_Job::class]))->unserialize($serialized);

		$this->assertInstanceOf(Untyped_Payload_Job::class, $restored);
		$this->assertInstanceOf('__PHP_Incomplete_Class', $restored->payload);
	}
}
