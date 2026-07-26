<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Brain\Monkey\Functions;
use WPTechnix\WP_Background_Jobs\Dispatchers\Async_Dispatcher;
use WPTechnix\WP_Background_Jobs\Support\Config;
use WPTechnix\WP_Background_Jobs\Support\Lock;
use WPTechnix\WP_Background_Jobs\Tests\Support\Fake_Queue;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;
use WPTechnix\WP_Background_Jobs\Worker;

/**
 * @see Async_Dispatcher
 */
final class Async_Dispatcher_Test extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Succeeding_Job::$handled = 0;

		$this->spy_on('add_action', true);
		$this->spy_on('wp_remote_post', []);
		$this->spy_on('wp_die', null);
	}

	/** @param array<string, mixed> $options */
	private function make(Fake_Queue $queue, array $options = []): Async_Dispatcher
	{
		$config = Config::create('test', 'wp_', $options);
		$worker = new Worker($queue, $config);
		$lock = new Lock($config->get_lock_name(), $config->get_lock_time());

		return new Async_Dispatcher($worker, $queue, $config, $lock);
	}

	private function hold_the_lock(): void
	{
		Functions\when('get_transient')->alias(
			static fn (string $name) => 'test_worker_lock' === $name ? time() : false
		);
	}

	/** @return list<array<int, mixed>> */
	private function shutdown_hooks(): array
	{
		return $this->calls_to_with('add_action', 'shutdown');
	}

	// ---- schedule() ----

	public function test_schedule_registers_both_ajax_endpoints(): void
	{
		$this->make(new Fake_Queue())->schedule();

		$this->assertCount(1, $this->calls_to_with('add_action', 'wp_ajax_test_run_worker'));
		$this->assertCount(1, $this->calls_to_with('add_action', 'wp_ajax_nopriv_test_run_worker'));
	}

	public function test_schedule_scopes_the_action_to_the_instance_key(): void
	{
		$config = Config::create('other', 'wp_');
		$queue = new Fake_Queue();
		$dispatcher = new Async_Dispatcher(
			new Worker($queue, $config),
			$queue,
			$config,
			new Lock($config->get_lock_name(), $config->get_lock_time())
		);

		$dispatcher->schedule();

		$this->assertCount(1, $this->calls_to_with('add_action', 'wp_ajax_other_run_worker'));
	}

	// ---- dispatch() ----

	public function test_dispatch_registers_the_shutdown_kick(): void
	{
		$this->make(new Fake_Queue())->dispatch('');

		$hooks = $this->shutdown_hooks();
		$this->assertCount(1, $hooks);
		$this->assertSame(PHP_INT_MAX, $hooks[0][2], 'The kick must run last, after the response is sent');
	}

	/**
	 * Queueing many jobs in one request must still produce a single loopback.
	 */
	public function test_dispatch_is_debounced_within_a_request(): void
	{
		$dispatcher = $this->make(new Fake_Queue());

		$dispatcher->dispatch('');
		$dispatcher->dispatch('emails');
		$dispatcher->dispatch('');

		$this->assertCount(1, $this->shutdown_hooks());
	}

	// ---- send_kick() ----

	public function test_send_kick_posts_a_non_blocking_loopback_request(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->send_kick();

		$calls = $this->calls_to('wp_remote_post');
		$this->assertCount(1, $calls);

		[$url, $args] = $calls[0];
		$this->assertStringContainsString('admin-ajax.php', $url);
		$this->assertStringContainsString('action=test_run_worker', $url);
		$this->assertStringContainsString('nonce=nonce-value', $url);
		$this->assertFalse($args['blocking'], 'The originating request must not wait for the worker');
		$this->assertSame(0.01, $args['timeout']);
	}

	/**
	 * Starting a worker for jobs that are not due yet would spin the loopback
	 * with nothing to do; the cron watchdog picks those up instead.
	 */
	public function test_send_kick_does_nothing_when_no_work_is_due(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1), 3600);

		$this->make($queue)->send_kick();

		$this->assertSame([], $this->calls_to('wp_remote_post'));
	}

	public function test_send_kick_does_nothing_on_an_empty_queue(): void
	{
		$this->make(new Fake_Queue())->send_kick();

		$this->assertSame([], $this->calls_to('wp_remote_post'));
	}

	public function test_send_kick_does_nothing_while_a_worker_is_running(): void
	{
		$this->hold_the_lock();

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->send_kick();

		$this->assertSame([], $this->calls_to('wp_remote_post'));
	}

	public function test_send_kick_forwards_cookies_so_the_nonce_check_passes(): void
	{
		$_COOKIE['wordpress_logged_in_test'] = 'cookie-value';

		try {
			$queue = new Fake_Queue();
			$queue->push(new Succeeding_Job(1));

			$this->make($queue)->send_kick();

			[, $args] = $this->calls_to('wp_remote_post')[0];
			$this->assertSame('cookie-value', $args['cookies']['wordpress_logged_in_test']);
		} finally {
			unset($_COOKIE['wordpress_logged_in_test']);
		}
	}

	public function test_send_kick_defaults_to_skipping_ssl_verification(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->send_kick();

		[, $args] = $this->calls_to('wp_remote_post')[0];
		$this->assertFalse($args['sslverify']);
	}

	public function test_send_kick_honours_the_sslverify_filter(): void
	{
		$this->filters['_loopback_sslverify'] = true;

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->send_kick();

		[, $args] = $this->calls_to('wp_remote_post')[0];
		$this->assertTrue($args['sslverify']);
	}

	public function test_send_kick_honours_the_request_args_filter(): void
	{
		$this->filters['_loopback_args'] = ['custom' => 'value'];

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->send_kick();

		[, $args] = $this->calls_to('wp_remote_post')[0];
		$this->assertSame('value', $args['custom']);
	}

	// ---- handle_request() ----

	public function test_handle_request_verifies_the_nonce_before_doing_anything(): void
	{
		$this->spy_on('check_ajax_referer', true);

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->handle_request();

		$this->assertSame([['test_run_worker', 'nonce']], $this->calls_to('check_ajax_referer'));
	}

	public function test_handle_request_takes_the_lock_and_drains_the_queue(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));
		$queue->push(new Succeeding_Job(2));

		$this->make($queue)->handle_request();

		$this->assertSame(2, Succeeding_Job::$handled);
		$this->assertTrue($queue->is_empty());
		$this->assertCount(1, $this->calls_to('wp_die'));
	}

	public function test_handle_request_releases_the_lock_when_the_run_finishes(): void
	{
		$this->spy_on('delete_transient', true);

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->handle_request();

		$this->assertSame(
			[['test_worker_lock']],
			$this->calls_to('delete_transient'),
			'A held lock would block processing until it expired'
		);
	}

	public function test_handle_request_does_not_run_when_another_worker_holds_the_lock(): void
	{
		$this->hold_the_lock();

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->handle_request();

		$this->assertSame(0, Succeeding_Job::$handled, 'Worker must not run when the lock is held');
		$this->assertCount(1, $this->calls_to('wp_die'), 'The request must still terminate cleanly');
	}

	/**
	 * With work left that is ready now, the worker chains another loopback rather
	 * than waiting for the next cron tick.
	 */
	public function test_handle_request_chains_when_work_remains(): void
	{
		$this->stub_memory_limit_to_stop_after_one_job();

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));
		$queue->push(new Succeeding_Job(2));

		$this->make($queue)->handle_request();

		$this->assertSame(1, Succeeding_Job::$handled, 'Guards the premise of this test');
		$this->assertCount(1, $this->shutdown_hooks());
	}

	public function test_handle_request_does_not_chain_when_the_queue_drains(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));

		$this->make($queue)->handle_request();

		$this->assertSame(1, Succeeding_Job::$handled);
		$this->assertSame([], $this->shutdown_hooks());
	}

	public function test_handle_request_does_not_chain_when_only_delayed_work_remains(): void
	{
		$this->stub_memory_limit_to_stop_after_one_job();

		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1));
		$queue->push(new Succeeding_Job(2), 3600);

		$this->make($queue)->handle_request();

		$this->assertSame([], $this->shutdown_hooks());
	}

	/**
	 * A run that processed nothing must not re-fire the loopback. On a host whose
	 * baseline memory sits above the ceiling that would spin forever, so the cron
	 * watchdog is left to make progress instead.
	 */
	public function test_handle_request_does_not_chain_when_it_made_no_progress(): void
	{
		$queue = new Fake_Queue();
		$queue->push(new Succeeding_Job(1), 3600);

		$this->make($queue)->handle_request();

		$this->assertSame(0, Succeeding_Job::$handled);
		$this->assertSame([], $this->shutdown_hooks());
	}

	private function stub_memory_limit_to_stop_after_one_job(): void
	{
		Functions\when('ini_get')->alias(
			static fn (string $option) => 'memory_limit' === $option ? '1M' : '0'
		);
	}
}
