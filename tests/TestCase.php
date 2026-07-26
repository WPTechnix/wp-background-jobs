<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use RuntimeException;

/**
 * Base test case wiring Brain Monkey and stubbing the WordPress functions used
 * across the library.
 *
 * Note on asserting WordPress calls: `Functions\expect()` only takes ownership of
 * a function when no stub exists for it yet (see brain/monkey inc/api.php). Every
 * function this class stubs in setUp() is therefore already claimed, and an
 * `expect()` on one of them would sit there recording nothing — a `->once()`
 * failing at teardown, and a `->never()` passing no matter what happened. Use
 * {@see TestCase::spy_on()} and {@see TestCase::calls_to()} instead: they record
 * real calls and let a test assert on arguments as well as counts.
 */
abstract class TestCase extends PHPUnitTestCase
{
	/**
	 * Filter overrides keyed by hook-name suffix.
	 *
	 * When `apply_filters` is called with a tag ending in one of these
	 * suffixes, the mapped value is returned instead of the default.
	 *
	 * @var array<string, mixed>
	 */
	public array $filters = [];

	/**
	 * Recorded `do_action` calls as `[tag, args]` pairs.
	 *
	 * @var list<array{0: string, 1: array<int, mixed>}>
	 */
	public array $actions = [];

	/**
	 * Recorded calls to functions passed to {@see TestCase::spy_on()}.
	 *
	 * @var array<string, list<array<int, mixed>>>
	 */
	public array $calls = [];

	protected function setUp(): void
	{
		parent::setUp();
		Monkey\setUp();
		$this->stub_wordpress_functions();
	}

	protected function tearDown(): void
	{
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stubs the WordPress functions the library calls so units can run in
	 * isolation.
	 */
	private function stub_wordpress_functions(): void
	{
		$self = $this;

		Functions\when('apply_filters')->alias(static function ($tag, $value = null, ...$args) use ($self) {
			foreach ($self->filters as $suffix => $override) {
				if (is_string($tag) && str_ends_with($tag, (string) $suffix)) {
					return $override;
				}
			}

			return $value;
		});

		Functions\when('do_action')->alias(static function ($tag, ...$args) use ($self) {
			$self->actions[] = [(string) $tag, $args];
		});

		Functions\when('add_action')->justReturn(true);
		Functions\when('add_filter')->justReturn(true);
		Functions\when('get_option')->justReturn(0);
		Functions\when('update_option')->justReturn(true);
		Functions\when('delete_option')->justReturn(true);
		Functions\when('get_transient')->justReturn(false);
		Functions\when('set_transient')->justReturn(true);
		Functions\when('delete_transient')->justReturn(true);
		Functions\when('wp_next_scheduled')->justReturn(false);
		Functions\when('wp_schedule_event')->justReturn(true);
		Functions\when('wp_unschedule_event')->justReturn(true);
		Functions\when('wp_clear_scheduled_hook')->justReturn(0);
		Functions\when('wp_get_schedule')->justReturn(false);
		Functions\when('admin_url')->alias(static fn ($path = '') => 'https://example.test/wp-admin/' . $path);
		Functions\when('wp_create_nonce')->justReturn('nonce-value');
		Functions\when('add_query_arg')->alias(static fn ($args, $url) => $url . '?' . http_build_query($args));
		Functions\when('esc_url_raw')->returnArg();
		Functions\when('check_ajax_referer')->justReturn(true);
		Functions\when('sanitize_key')->returnArg();
		Functions\when('wp_unslash')->returnArg();
		Functions\when('wp_remote_post')->justReturn([]);
		Functions\when('wp_die')->justReturn(null);
		Functions\when('dbDelta')->justReturn([]);
	}

	/**
	 * Replaces a stubbed WordPress function with a spy that records every call.
	 *
	 * @param string        $function The function name.
	 * @param mixed         $return   Value the spy returns.
	 * @param callable|null $callback Optional callable producing the return value
	 *                                from the call arguments, used when the code
	 *                                under test needs a response that varies.
	 */
	protected function spy_on(string $function, mixed $return = null, ?callable $callback = null): void
	{
		$self = $this;
		$this->calls[$function] ??= [];

		Functions\when($function)->alias(
			static function (...$args) use ($self, $function, $return, $callback) {
				$self->calls[$function][] = $args;

				return null === $callback ? $return : $callback(...$args);
			}
		);
	}

	/**
	 * Returns the argument lists of every recorded call to a spied function.
	 *
	 * @param string $function The function name.
	 *
	 * @return list<array<int, mixed>> One entry per call.
	 */
	protected function calls_to(string $function): array
	{
		if (! array_key_exists($function, $this->calls)) {
			throw new RuntimeException(
				sprintf('No spy is installed for "%s". Call spy_on() before asserting on it.', $function)
			);
		}

		return $this->calls[$function];
	}

	/**
	 * Returns the recorded calls to a spied function whose first argument matches.
	 *
	 * Useful for hook registrations, where a single function such as `add_action`
	 * receives calls for several different hooks.
	 *
	 * @param string $function The function name.
	 * @param string $first    The first argument to match.
	 *
	 * @return list<array<int, mixed>> The matching calls.
	 */
	protected function calls_to_with(string $function, string $first): array
	{
		return array_values(
			array_filter(
				$this->calls_to($function),
				static fn (array $args) => ($args[0] ?? null) === $first
			)
		);
	}

	/**
	 * Returns the tags of all recorded `do_action` calls.
	 *
	 * @return list<string>
	 */
	protected function fired_action_tags(): array
	{
		return array_map(static fn ($entry) => $entry[0], $this->actions);
	}

	/**
	 * Returns the arguments of the first `do_action` call with the given tag.
	 *
	 * @param string $tag The action tag.
	 *
	 * @return array<int, mixed>|null The arguments, or null when never fired.
	 */
	protected function fired_action_args(string $tag): ?array
	{
		foreach ($this->actions as [$fired, $args]) {
			if ($fired === $tag) {
				return $args;
			}
		}

		return null;
	}

	/**
	 * Interpolates a `wpdb::prepare()` style query the way wpdb would.
	 *
	 * Mocking `prepare()` as the identity function leaves `%s` and `%d` in the
	 * query, which hides both the bound values and any mismatch between the
	 * number of placeholders and the number of arguments. Substituting here keeps
	 * the generated SQL assertable without a database, and the placeholder count
	 * check catches a query built with the wrong number of values.
	 *
	 * @param string $query The query containing placeholders.
	 * @param mixed  ...$args The values to bind, or a single array of them.
	 *
	 * @return string The interpolated query.
	 */
	public static function prepare_sql(string $query, mixed ...$args): string
	{
		if (1 === count($args) && is_array($args[0])) {
			$args = array_values($args[0]);
		}

		$index = 0;
		$sql = (string) preg_replace_callback(
			'/%[sdf]/',
			static function (array $match) use (&$index, $args): string {
				if (! array_key_exists($index, $args)) {
					throw new RuntimeException('prepare(): more placeholders than arguments.');
				}

				$value = $args[$index++];

				if ('%d' === $match[0]) {
					return (string) (int) $value;
				}

				if ('%f' === $match[0]) {
					return (string) (float) $value;
				}

				return "'" . str_replace("'", "''", (string) $value) . "'";
			},
			$query
		);

		if ($index !== count($args)) {
			throw new RuntimeException(
				sprintf('prepare(): %d placeholders for %d arguments.', $index, count($args))
			);
		}

		return $sql;
	}
}
