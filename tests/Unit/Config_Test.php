<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use InvalidArgumentException;
use WPTechnix\WP_Background_Jobs\Support\Config;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

final class Config_Test extends TestCase
{
	public function test_create_builds_table_and_option_names(): void
	{
		$config = Config::create('myplugin', 'wp_');

		$this->assertSame('wp_myplugin_jobs', $config->get_jobs_table());
		$this->assertSame('wp_myplugin_job_failures', $config->get_failures_table());
		$this->assertSame('myplugin_jobs_db_version', $config->get_version_option());
		$this->assertSame('myplugin', $config->get_key());
	}

	/**
	 * These names are the contract between the manager, the cron dispatcher and
	 * the lock. Uninstall clears the event and transient by asking Config for
	 * them, so a change here without a matching change there orphans them.
	 */
	public function test_create_builds_runtime_names(): void
	{
		$config = Config::create('myplugin', 'wp_');

		$this->assertSame('myplugin_cron_worker', $config->get_cron_hook());
		$this->assertSame('myplugin_cron_interval', $config->get_cron_schedule_name());
		$this->assertSame('myplugin_worker_lock', $config->get_lock_name());
	}

	public function test_names_are_scoped_by_the_table_prefix(): void
	{
		$config = Config::create('myplugin', 'wp_7_');

		$this->assertSame('wp_7_myplugin_jobs', $config->get_jobs_table());
		$this->assertSame('wp_7_myplugin_job_failures', $config->get_failures_table());
		$this->assertSame(
			'myplugin_jobs_db_version',
			$config->get_version_option(),
			'The version option is stored per site, so it must not carry the prefix'
		);
	}

	/** @return array<string, array{string}> */
	public static function invalid_key_provider(): array
	{
		return [
			'spaces' => ['Bad Key'],
			'uppercase' => ['MyPlugin'],
			'hyphen' => ['my-plugin'],
			'backtick' => ['my`plugin'],
			'empty' => [''],
			'sql fragment' => ['jobs; DROP TABLE x'],
		];
	}

	/** @dataProvider invalid_key_provider */
	public function test_invalid_key_throws(string $key): void
	{
		$this->expectException(InvalidArgumentException::class);
		Config::create($key, 'wp_');
	}

	/**
	 * MySQL caps an identifier at 64 characters. An over-long key produced table
	 * names that could not be created, and the installer then recorded the schema
	 * as installed, so every later queue call failed silently.
	 */
	public function test_over_long_key_throws(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('41 characters long');

		Config::create(str_repeat('a', 41), 'wp_');
	}

	public function test_longest_accepted_key_still_fits_a_table_identifier(): void
	{
		$config = Config::create(str_repeat('a', 40), 'wp_12_');

		$this->assertLessThanOrEqual(64, strlen($config->get_failures_table()));
		$this->assertLessThanOrEqual(64, strlen($config->get_jobs_table()));
	}

	public function test_defaults(): void
	{
		$config = Config::create('test', 'wp_');

		$this->assertSame(3, $config->get_max_attempts());
		$this->assertSame(20, $config->get_time_limit());
		$this->assertSame(0.8, $config->get_memory_factor());
		$this->assertSame(300, $config->get_reserve_timeout());
		$this->assertSame(300, $config->get_lock_time());
		$this->assertSame(60, $config->get_cron_interval());
		$this->assertTrue($config->get_allowed_job_classes());
	}

	public function test_options_override_defaults(): void
	{
		$config = Config::create('test', 'wp_', [
			'max_attempts' => 7,
			'time_limit' => 5,
			'reserve_timeout' => 120,
			'lock_time' => 90,
			'cron_interval' => 45,
			'allowed_job_classes' => ['Foo'],
		]);

		$this->assertSame(7, $config->get_max_attempts());
		$this->assertSame(5, $config->get_time_limit());
		$this->assertSame(120, $config->get_reserve_timeout());
		$this->assertSame(90, $config->get_lock_time());
		$this->assertSame(45, $config->get_cron_interval());
		$this->assertSame(['Foo'], $config->get_allowed_job_classes());
	}

	public function test_create_accepts_allowed_job_classes_false(): void
	{
		$config = Config::create('test', 'wp_', ['allowed_job_classes' => false]);

		$this->assertFalse($config->get_allowed_job_classes());
	}

	/** @return array<string, array{float, float}> */
	public static function memory_factor_provider(): array
	{
		return [
			'zero falls back to default' => [0.0, 0.8],
			'negative falls back to default' => [-1.0, 0.8],
			'above one is capped' => [2.5, 1.0],
			'valid passes through' => [0.5, 0.5],
		];
	}

	/** @dataProvider memory_factor_provider */
	public function test_memory_factor_clamping(float $input, float $expected): void
	{
		$config = Config::create('test', 'wp_', ['memory_factor' => $input]);

		$this->assertSame($expected, $config->get_memory_factor());
	}

	/** @return array<string, array{int, int}> */
	public static function backoff_provider(): array
	{
		return [
			'attempt 0' => [0, 60],
			'attempt 1' => [1, 60],
			'attempt 2' => [2, 120],
			'attempt 3' => [3, 240],
			'attempt 4' => [4, 480],
			'attempt 5' => [5, 960],
			'attempt 6' => [6, 1920],
			'attempt 7' => [7, 3600],
			'attempt 100 (capped)' => [100, 3600],
		];
	}

	/** @dataProvider backoff_provider */
	public function test_backoff_values(int $attempt, int $expected): void
	{
		$config = Config::create('test', 'wp_');

		$this->assertSame($expected, $config->backoff($attempt));
	}
}
