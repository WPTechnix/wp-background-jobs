<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Brain\Monkey\Functions;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use WPTechnix\WP_Background_Jobs\Schema\Installer;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

/**
 * @see Installer
 */
final class Installer_Test extends TestCase
{
	private const DB_VERSION = 100_003;

	private const JOBS_TABLE = 'wp_test_jobs';

	private const FAILURES_TABLE = 'wp_test_failures';

	/**
	 * The statements passed to dbDelta during the test.
	 *
	 * @var list<string>
	 */
	private array $schema = [];

	protected function setUp(): void
	{
		parent::setUp();

		$schema = &$this->schema;
		Functions\when('dbDelta')->alias(
			static function (string $sql) use (&$schema) {
				$schema[] = $sql;

				return [];
			}
		);
	}

	/**
	 * @param object $wpdb        The mocked database object.
	 * @param bool   $tables_made Whether the post-dbDelta existence check finds the tables.
	 */
	private function make_installer(object $wpdb, bool $tables_made = true): Installer
	{
		$wpdb->shouldReceive('get_var')->andReturnUsing(
			static function (string $query) use ($tables_made) {
				if (! $tables_made) {
					return null;
				}

				// Answer the existence probe with the real table name, undoing the
				// LIKE escaping the installer applies to the pattern.
				preg_match("/'([^']+)'/", $query, $matches);

				return isset($matches[1]) ? stripslashes($matches[1]) : null;
			}
		)->byDefault();

		$wpdb->shouldReceive('prepare')->andReturnUsing(
			static fn (string $query, ...$args) => TestCase::prepare_sql($query, ...$args)
		)->byDefault();

		$wpdb->shouldReceive('esc_like')->andReturnUsing(
			static fn (string $text) => addcslashes($text, '_%\\')
		)->byDefault();

		return new Installer($wpdb, self::JOBS_TABLE, self::FAILURES_TABLE, 'test_db_version');
	}

	private function stub_installed_version(mixed $version): void
	{
		Functions\when('get_option')->alias(
			static fn (string $option, $default = false) => 'test_db_version' === $option ? $version : $default
		);
	}

	// ---- Constructor ----

	/** @return array<string, array{string, string}> */
	public static function invalid_table_provider(): array
	{
		return [
			'sql in jobs table' => ['wp_jobs; DROP TABLE users;', self::FAILURES_TABLE],
			'hyphen in failures table' => [self::JOBS_TABLE, 'wp-failures'],
			'empty jobs table' => ['', self::FAILURES_TABLE],
		];
	}

	/** @dataProvider invalid_table_provider */
	public function test_constructor_rejects_invalid_table_names(string $jobs, string $failures): void
	{
		$this->expectException(InvalidArgumentException::class);

		new Installer(Mockery::mock('wpdb'), $jobs, $failures, 'version');
	}

	// ---- install() ----

	public function test_install_is_a_noop_when_the_schema_is_current(): void
	{
		$this->stub_installed_version(self::DB_VERSION);
		$this->spy_on('update_option', true);

		$installer = $this->make_installer(Mockery::mock('wpdb'));
		$installer->install();

		$this->assertSame([], $this->schema, 'dbDelta must not run');
		$this->assertSame([], $this->calls_to('update_option'));
	}

	public function test_install_is_a_noop_when_a_newer_schema_is_recorded(): void
	{
		$this->stub_installed_version(self::DB_VERSION + 1);

		$installer = $this->make_installer(Mockery::mock('wpdb'));
		$installer->install();

		$this->assertSame([], $this->schema);
	}

	public function test_install_runs_the_schema_update_when_outdated(): void
	{
		$this->stub_installed_version(0);
		$this->spy_on('update_option', true);

		$wpdb = Mockery::mock('wpdb');
		$wpdb->shouldReceive('get_charset_collate')->once()->andReturn('DEFAULT CHARACTER SET utf8mb4');

		$this->make_installer($wpdb)->install();

		$this->assertCount(2, $this->schema, 'Both tables must be created');
		$this->assertSame(
			[['test_db_version', self::DB_VERSION]],
			$this->calls_to('update_option')
		);
	}

	/** @return array<string, array{mixed}> */
	public static function unusable_version_provider(): array
	{
		return [
			'non numeric' => ['abc'],
			'missing option' => [false],
			'empty string' => [''],
			'array' => [['nope']],
		];
	}

	/** @dataProvider unusable_version_provider */
	public function test_install_treats_an_unusable_version_option_as_not_installed(mixed $stored): void
	{
		$this->stub_installed_version($stored);

		$wpdb = Mockery::mock('wpdb');
		$wpdb->shouldReceive('get_charset_collate')->once()->andReturn('');

		$this->make_installer($wpdb)->install();

		$this->assertCount(2, $this->schema);
	}

	/**
	 * dbDelta signals problems by returning messages rather than throwing, so a
	 * CREATE TABLE the database refused would otherwise be recorded as a
	 * successful install and never retried, leaving every queue operation to fail
	 * against tables that do not exist.
	 */
	public function test_install_refuses_to_record_a_version_when_the_tables_are_missing(): void
	{
		$this->stub_installed_version(0);
		$this->spy_on('update_option', true);

		$wpdb = Mockery::mock('wpdb');
		$wpdb->shouldReceive('get_charset_collate')->once()->andReturn('');

		$installer = $this->make_installer($wpdb, false);

		try {
			$installer->install();
			$this->fail('Expected a RuntimeException naming the missing tables');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString(self::JOBS_TABLE, $exception->getMessage());
			$this->assertStringContainsString(self::FAILURES_TABLE, $exception->getMessage());
		}

		$this->assertSame(
			[],
			$this->calls_to('update_option'),
			'A failed install must stay retryable on the next activation'
		);
	}

	// ---- schema shape ----

	/**
	 * The payload columns hold PHP serialize() output, which is binary for any
	 * job property carrying non UTF-8 data. A text column under utf8mb4 has that
	 * stripped on the way in, so the row inserts and then cannot be read back.
	 */
	public function test_payload_columns_are_binary(): void
	{
		$this->install_fresh();

		foreach ($this->schema as $sql) {
			$this->assertStringContainsString('payload LONGBLOB NOT NULL', $sql);
			$this->assertStringNotContainsString('payload LONGTEXT', $sql);
		}
	}

	public function test_jobs_table_carries_the_columns_the_queue_reads(): void
	{
		$this->install_fresh();

		$jobs = $this->schema[0];
		$this->assertStringContainsString('CREATE TABLE ' . self::JOBS_TABLE, $jobs);

		foreach (['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at'] as $column) {
			$this->assertStringContainsString($column, $jobs);
		}

		$this->assertStringContainsString(
			'attempts TINYINT(3) UNSIGNED',
			$jobs,
			'The worker caps its attempt ceiling to this column width'
		);
		$this->assertStringContainsString('reserved_at DATETIME NULL DEFAULT NULL', $jobs);
		$this->assertStringContainsString('PRIMARY KEY  (id)', $jobs, 'dbDelta requires the double space');
	}

	public function test_jobs_table_indexes_the_reservation_lookup(): void
	{
		$this->install_fresh();

		$jobs = $this->schema[0];
		$this->assertStringContainsString('KEY queue_reserved_available (queue, reserved_at, available_at)', $jobs);
		$this->assertStringContainsString('KEY reserved_available (available_at, reserved_at)', $jobs);
	}

	public function test_failures_table_carries_the_columns_the_queue_reads(): void
	{
		$this->install_fresh();

		$failures = $this->schema[1];
		$this->assertStringContainsString('CREATE TABLE ' . self::FAILURES_TABLE, $failures);

		foreach (['id', 'queue', 'payload', 'exception', 'failed_at'] as $column) {
			$this->assertStringContainsString($column, $failures);
		}
	}

	public function test_schema_uses_the_site_charset(): void
	{
		$this->stub_installed_version(0);

		$wpdb = Mockery::mock('wpdb');
		$wpdb->shouldReceive('get_charset_collate')->once()->andReturn('DEFAULT CHARACTER SET utf8mb4');

		$this->make_installer($wpdb)->install();

		foreach ($this->schema as $sql) {
			$this->assertStringContainsString('DEFAULT CHARACTER SET utf8mb4', $sql);
		}
	}

	private function install_fresh(): void
	{
		$this->stub_installed_version(0);

		$wpdb = Mockery::mock('wpdb');
		$wpdb->shouldReceive('get_charset_collate')->once()->andReturn('');

		$this->make_installer($wpdb)->install();
	}

	// ---- uninstall() ----

	public function test_uninstall_drops_both_tables_and_the_version_option(): void
	{
		$dropped = [];

		$wpdb = Mockery::mock('wpdb');
		$wpdb->shouldReceive('query')->twice()->andReturnUsing(
			static function (string $query) use (&$dropped) {
				$dropped[] = $query;

				return 0;
			}
		);

		$this->spy_on('delete_option', true);

		$this->make_installer($wpdb)->uninstall();

		$this->assertSame(
			[
				'DROP TABLE IF EXISTS ' . self::JOBS_TABLE,
				'DROP TABLE IF EXISTS ' . self::FAILURES_TABLE,
			],
			$dropped
		);
		$this->assertSame([['test_db_version']], $this->calls_to('delete_option'));
	}

	// ---- environment guard ----

	public function test_install_fails_loudly_when_wordpress_upgrade_helpers_are_missing(): void
	{
		$this->stub_installed_version(0);

		$wpdb = Mockery::mock('wpdb');
		$wpdb->shouldReceive('get_charset_collate')->once()->andReturn('');

		$installer = $this->make_installer($wpdb);

		$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
		$backup = $upgrade . '.bak';

		if (file_exists($upgrade)) {
			rename($upgrade, $backup);
		}

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('WordPress upgrade.php is missing');

			$installer->install();
		} finally {
			if (file_exists($backup)) {
				rename($backup, $upgrade);
			}
		}
	}
}
