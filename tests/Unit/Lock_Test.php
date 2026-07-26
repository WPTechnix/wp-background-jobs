<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Brain\Monkey\Functions;
use WPTechnix\WP_Background_Jobs\Support\Lock;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

final class Lock_Test extends TestCase
{
	public function test_is_locked_true_when_transient_exists(): void
	{
		Functions\when('get_transient')->alias(
			static fn (string $name) => $name === 'my_worker_lock' ? time() : false
		);

		$lock = new Lock('my_worker_lock', 60);

		$this->assertTrue($lock->is_locked());
	}

	public function test_is_locked_false_when_transient_missing(): void
	{
		$lock = new Lock('my_worker_lock', 60);

		$this->assertFalse($lock->is_locked());
	}

	public function test_acquire_unlocked(): void
	{
		$captured = null;
		Functions\when('set_transient')->alias(
			static function (string $name, int $value, int $ttl) use (&$captured) {
				$captured = [$name, $value, $ttl];

				return true;
			}
		);

		$lock = new Lock('my_worker_lock', 60);

		$this->assertTrue($lock->acquire());
		$this->assertNotNull($captured);
		$this->assertSame('my_worker_lock', $captured[0]);
		$this->assertIsInt($captured[1]);
		$this->assertSame(60, $captured[2]);
	}

	public function test_acquire_locked(): void
	{
		Functions\when('get_transient')->alias(
			static fn (string $name) => $name === 'my_worker_lock' ? time() : false
		);

		$lock = new Lock('my_worker_lock', 60);

		$this->assertFalse($lock->acquire());
	}

	public function test_release(): void
	{
		$captured = null;
		Functions\when('delete_transient')->alias(
			static function (string $name) use (&$captured) {
				$captured = $name;

				return true;
			}
		);

		$lock = new Lock('my_worker_lock', 60);
		$lock->release();

		$this->assertSame('my_worker_lock', $captured);
	}

	/**
	 * Exercises the lock against a transient store that actually remembers what
	 * was written, which is the only way the acquire/release cycle it exists for
	 * gets covered end to end.
	 */
	public function test_acquire_release_cycle_against_a_stateful_store(): void
	{
		$store = [];

		// A regular closure, not an arrow function: the store has to be captured
		// by reference for writes made through set_transient to be visible here.
		Functions\when('get_transient')->alias(
			static function (string $name) use (&$store) {
				return $store[$name] ?? false;
			}
		);
		Functions\when('set_transient')->alias(
			static function (string $name, $value, int $ttl) use (&$store) {
				$store[$name] = $value;

				return true;
			}
		);
		Functions\when('delete_transient')->alias(
			static function (string $name) use (&$store) {
				unset($store[$name]);

				return true;
			}
		);

		$first = new Lock('my_worker_lock', 60);
		$second = new Lock('my_worker_lock', 60);

		$this->assertTrue($first->acquire(), 'The first worker takes the lock');
		$this->assertFalse($second->acquire(), 'A second worker must be turned away');
		$this->assertTrue($second->is_locked());

		$first->release();

		$this->assertFalse($second->is_locked());
		$this->assertTrue($second->acquire(), 'The lock is available again once released');
	}

	/**
	 * The transient stores a truthy timestamp on purpose: `is_locked()` compares
	 * against false, so a falsy payload would read as unlocked.
	 */
	public function test_acquire_stores_a_truthy_value(): void
	{
		$captured = null;
		Functions\when('set_transient')->alias(
			static function (string $name, $value, int $ttl) use (&$captured) {
				$captured = $value;

				return true;
			}
		);

		(new Lock('my_worker_lock', 60))->acquire();

		$this->assertNotSame(false, $captured);
		$this->assertNotSame(0, $captured);
	}

	public function test_constructor_enforces_minimum_ttl(): void
	{
		$captured_ttl = null;
		Functions\when('set_transient')->alias(
			static function (string $name, int $value, int $ttl) use (&$captured_ttl) {
				$captured_ttl = $ttl;

				return true;
			}
		);

		$lock = new Lock('my_worker_lock', -10);
		$lock->acquire();

		$this->assertSame(1, $captured_ttl);
	}
}
