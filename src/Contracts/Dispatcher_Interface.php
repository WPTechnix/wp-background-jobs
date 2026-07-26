<?php
/**
 * Contract for the strategy that triggers background processing.
 */

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Contracts;

/**
 * Interface Dispatcher_Interface.
 *
 * A dispatcher decides how the worker is started after a job is queued. The
 * library ships an asynchronous loopback dispatcher, a WP-Cron watchdog, and a
 * synchronous dispatcher for tests; which of them a manager uses is chosen with
 * the `driver` option. The interface exists to keep those three interchangeable
 * behind one contract. There is no public registration point for a fourth, so
 * treat it as an internal seam rather than a supported extension hook.
 */
interface Dispatcher_Interface {

	/**
	 * Registers any long lived triggers (hooks, cron events).
	 *
	 * Called once when the manager boots. Implementations should be idempotent.
	 */
	public function schedule(): void;

	/**
	 * Requests that the worker runs as soon as possible.
	 *
	 * @param string $queue Advisory signal indicating which queue received new work.
	 *                      Implementations may choose to process all queues to prevent starvation.
	 */
	public function dispatch( string $queue ): void;
}
