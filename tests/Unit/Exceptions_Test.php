<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use RuntimeException;
use WPTechnix\WP_Background_Jobs\Exceptions\Background_Jobs_Exception;
use WPTechnix\WP_Background_Jobs\Exceptions\Invalid_Job_Exception;
use WPTechnix\WP_Background_Jobs\Exceptions\Max_Attempts_Exceeded_Exception;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

/**
 * The exception hierarchy is the library's public error-handling contract:
 * everything it throws must be catchable with a single `catch` on the base type,
 * and that base must stay a RuntimeException so existing handlers keep working.
 *
 * @see Background_Jobs_Exception
 */
final class Exceptions_Test extends TestCase
{
	/** @return array<string, array{class-string<Background_Jobs_Exception>}> */
	public static function exception_provider(): array
	{
		return [
			'invalid job' => [Invalid_Job_Exception::class],
			'max attempts exceeded' => [Max_Attempts_Exceeded_Exception::class],
		];
	}

	/**
	 * @param class-string<Background_Jobs_Exception> $class
	 *
	 * @dataProvider exception_provider
	 */
	public function test_every_library_exception_shares_one_catchable_base(string $class): void
	{
		$exception = new $class('boom');

		$this->assertInstanceOf(Background_Jobs_Exception::class, $exception);
		$this->assertInstanceOf(RuntimeException::class, $exception);
		$this->assertSame('boom', $exception->getMessage());
	}

	public function test_the_base_type_cannot_be_thrown_on_its_own(): void
	{
		$this->assertTrue(
			(new \ReflectionClass(Background_Jobs_Exception::class))->isAbstract(),
			'The base exists to be caught, not raised'
		);
	}
}
