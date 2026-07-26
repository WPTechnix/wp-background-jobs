<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Support;

/**
 * Collects what the WP-CLI stubs in the bootstrap were asked to output.
 *
 * WP_CLI is a global class defined before the autoloader runs, so it records
 * here rather than holding state itself, which keeps the assertions in one place
 * and lets a test reset between cases.
 */
final class CLI_Recorder
{
	/**
	 * Commands registered through `WP_CLI::add_command()`.
	 *
	 * @var list<array{0: string, 1: mixed}>
	 */
	public static array $commands = [];

	/**
	 * Messages passed to `WP_CLI::line()`.
	 *
	 * @var list<string>
	 */
	public static array $lines = [];

	/**
	 * Messages passed to `WP_CLI::success()`.
	 *
	 * @var list<string>
	 */
	public static array $successes = [];

	/**
	 * Messages passed to `WP_CLI::error()`.
	 *
	 * @var list<string>
	 */
	public static array $errors = [];

	/**
	 * Tables rendered through `WP_CLI\Utils\format_items()`.
	 *
	 * @var list<array{format: string, items: array<int, mixed>, columns: array<int, string>}>
	 */
	public static array $tables = [];

	public static function reset(): void
	{
		self::$commands = [];
		self::$lines = [];
		self::$successes = [];
		self::$errors = [];
		self::$tables = [];
	}
}
