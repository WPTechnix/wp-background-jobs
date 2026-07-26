<?php
/**
 * Safe serialization of jobs to and from their stored representation.
 */

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Support;

use Throwable;
use WPTechnix\WP_Background_Jobs\Contracts\Job_Interface;

/**
 * Class Serializer.
 *
 * Wraps native PHP serialization with an allowed classes guard so untrusted or
 * stale rows cannot instantiate arbitrary objects during unserialization.
 *
 * When an allow list is used it must name every class the payload contains, not
 * just the job itself. A nested value object left off the list is restored as a
 * `__PHP_Incomplete_Class`, which either fails to assign to a typed property or
 * blows up later inside the job.
 */
final class Serializer {

	/**
	 * Classes permitted during unserialization.
	 *
	 * True allows any class, false allows none, and an array restricts to the
	 * listed class names.
	 *
	 * @var list<class-string>|bool
	 */
	private array|bool $allowed_classes;

	/**
	 * Serializer constructor.
	 *
	 * @param list<class-string>|bool $allowed_classes Classes allowed during unserialization.
	 */
	public function __construct( array|bool $allowed_classes = true ) {
		$this->allowed_classes = $allowed_classes;
	}

	/**
	 * Serializes a job into a storable string.
	 *
	 * @param Job_Interface $job The job to serialize.
	 *
	 * @return string The serialized payload.
	 */
	public function serialize( Job_Interface $job ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		return serialize( $job );
	}

	/**
	 * Restores a job from its stored string.
	 *
	 * Never throws. Silencing only suppresses the warning a malformed payload
	 * raises; unserialization itself can still throw, for example when a
	 * disallowed nested class is assigned to a typed property or when a
	 * `__wakeup()` implementation fails. Those throwables are caught here so a
	 * single unreadable row cannot take down the worker: the caller treats a
	 * null result as an unusable payload and retires the row instead.
	 *
	 * @param string $payload The serialized payload.
	 *
	 * @return Job_Interface|null The restored job, or null when the payload is not a valid job.
	 */
	public function unserialize( string $payload ): ?Job_Interface {
		if ( '' === $payload ) {
			return null;
		}

		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			$value = @unserialize( $payload, [ 'allowed_classes' => $this->allowed_classes ] );
		} catch ( Throwable $exception ) {
			unset( $exception );
			return null;
		}

		if ( ! $value instanceof Job_Interface ) {
			return null;
		}

		return $value;
	}
}
