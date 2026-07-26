<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use WPTechnix\WP_Background_Jobs\Contracts\Job_Interface;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

final class Job_Test extends TestCase
{
	public function test_default_queue(): void
	{
		$job = new Succeeding_Job();

		$this->assertSame('default', $job->get_queue());
	}

	public function test_on_queue_routes_the_job(): void
	{
		$job = new Succeeding_Job();
		$returned = $job->on_queue('emails');

		$this->assertSame($job, $returned);
		$this->assertSame('emails', $job->get_queue());
	}

	public function test_default_config_sentinels(): void
	{
		$job = new Succeeding_Job();

		$this->assertSame(0, $job->get_max_attempts());
		$this->assertSame(-1, $job->get_backoff(1));
	}

	public function test_metadata_accessors(): void
	{
		$job = new Succeeding_Job();

		$this->assertNull($job->get_id());
		$this->assertSame(0, $job->get_attempts());

		$job->set_id(15);
		$job->set_attempts(2);

		$this->assertSame(15, $job->get_id());
		$this->assertSame(2, $job->get_attempts());
	}

	/**
	 * The base class default has to match the jobs table's own column default, or
	 * a row written outside push() would land on a queue nothing pops from.
	 */
	public function test_default_queue_matches_the_schema_default(): void
	{
		$this->assertSame('default', (new Succeeding_Job())->get_queue());
	}

	public function test_on_queue_can_be_called_repeatedly(): void
	{
		$job = new Succeeding_Job();

		$job->on_queue('emails')->on_queue('reports');

		$this->assertSame('reports', $job->get_queue());
	}

	/**
	 * The identifier and attempt count are runtime metadata the queue restores
	 * from dedicated columns, so whatever the payload carried is overwritten and
	 * never trusted.
	 */
	public function test_queue_metadata_is_reassignable_after_restore(): void
	{
		$job = new Succeeding_Job();
		$job->set_id(1);
		$job->set_attempts(9);

		$job->set_id(42);
		$job->set_attempts(3);

		$this->assertSame(42, $job->get_id());
		$this->assertSame(3, $job->get_attempts());
	}

	public function test_job_satisfies_the_queue_contract(): void
	{
		$this->assertInstanceOf(Job_Interface::class, new Succeeding_Job());
	}
}
