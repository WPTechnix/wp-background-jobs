<?php

declare(strict_types=1);

namespace WP_CLI\Utils {

	use WPTechnix\WP_Background_Jobs\Tests\Support\CLI_Recorder;

	if (! function_exists('WP_CLI\Utils\format_items')) {
		/**
		 * Records the rendered table instead of writing to stdout.
		 *
		 * @param string            $format  The output format.
		 * @param array<int, mixed> $items   The rows.
		 * @param array<int, string>|string $columns The columns to show.
		 */
		function format_items($format, $items, $columns)
		{
			CLI_Recorder::$tables[] = [
				'format' => (string) $format,
				'items' => (array) $items,
				'columns' => is_string($columns) ? explode(',', $columns) : (array) $columns,
			];
		}
	}
}

namespace {

	use WPTechnix\WP_Background_Jobs\Tests\Support\CLI_Recorder;

	require_once __DIR__ . '/../vendor/autoload.php';

	if (! defined('ARRAY_A')) {
		define('ARRAY_A', 'ARRAY_A');
	}

	if (! defined('OBJECT')) {
		define('OBJECT', 'OBJECT');
	}

	if (! class_exists('WP_CLI')) {
		/**
		 * Minimal stand-in for the WP-CLI runner. Output is recorded through
		 * {@see CLI_Recorder} so tests can assert on what a command reported.
		 */
		class WP_CLI
		{
			public static function add_command($name, $callable)
			{
				CLI_Recorder::$commands[] = [(string) $name, $callable];
			}

			public static function success($msg)
			{
				CLI_Recorder::$successes[] = (string) $msg;
			}

			public static function line($msg)
			{
				CLI_Recorder::$lines[] = (string) $msg;
			}

			public static function error($msg)
			{
				CLI_Recorder::$errors[] = (string) $msg;
			}
		}
	}

	if (! class_exists('wpdb')) {
		/**
		 * Minimal stand-in for the WordPress `$wpdb` class so the queue can be unit
		 * tested (and mocked with Mockery) without loading WordPress.
		 */
		class wpdb
		{
			public string $prefix = 'wp_';

			public int $insert_id = 0;

			public function prepare($query, ...$args)
			{
				return $query;
			}

			public function query($query)
			{
				return 0;
			}

			public function get_var($query)
			{
				return null;
			}

			public function get_row($query, $output = null)
			{
				return null;
			}

			public function get_results($query, $output = null)
			{
				return [];
			}

			public function get_col($query)
			{
				return [];
			}

			public function insert($table, $data, $format = null)
			{
				return 1;
			}

			public function update($table, $data, $where, $format = null, $where_format = null)
			{
				return 1;
			}

			public function delete($table, $where, $where_format = null)
			{
				return 1;
			}

			public function esc_like($text)
			{
				return $text;
			}

			public function get_charset_collate()
			{
				return '';
			}
		}
	}

	if (! defined('ABSPATH')) {
		// The installer requires wp-admin/includes/upgrade.php before calling
		// dbDelta, so a stand-in has to exist on disk for that require to resolve.
		$abspath = sys_get_temp_dir() . '/wp-bg-jobs-abspath/';
		define('ABSPATH', $abspath);
		@mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
		if (! file_exists(ABSPATH . 'wp-admin/includes/upgrade.php')) {
			file_put_contents(ABSPATH . 'wp-admin/includes/upgrade.php', '<?php // Dummy upgrade.php');
		}
	}
}
