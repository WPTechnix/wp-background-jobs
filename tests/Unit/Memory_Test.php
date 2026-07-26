<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use Brain\Monkey\Functions;
use WPTechnix\WP_Background_Jobs\Support\Memory;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

final class Memory_Test extends TestCase
{
	/** @return array<string, array{string, int}> */
	public static function parse_bytes_provider(): array
	{
		return [
			'1 GB' => ['1G', 1_024 * 1_024 * 1_024],
			'256 MB' => ['256M', 256 * 1_024 * 1_024],
			'512 KB' => ['512k', 512 * 1_024],
			'bare integer' => ['1024', 1024],
			'empty string' => ['', 0],
			'whitespace trimmed' => [' 256M ', 256 * 1_024 * 1_024],
			'unknown unit treated as bytes' => ['256X', 256],
			'lowercase g' => ['1g', 1_024 * 1_024 * 1_024],
			'uppercase k' => ['512K', 512 * 1_024],
			'zero' => ['0', 0],
			// Matches how PHP's own ini parser reads a shorthand value.
			'fractional value truncates' => ['1.5G', 1_024 * 1_024 * 1_024],
			'unit only' => ['M', 0],
		];
	}

	/** @dataProvider parse_bytes_provider */
	public function test_parse_bytes(string $input, int $expected): void
	{
		$this->assertSame($expected, Memory::parse_bytes($input));
	}

	/** @return array<string, array{mixed, int}> */
	public static function get_limit_provider(): array
	{
		return [
			'empty string' => ['', 1_073_741_824],
			'unlimited (-1)' => ['-1', 1_073_741_824],
			'zero' => ['0', 1_073_741_824],
			'256M' => ['256M', 256 * 1_024 * 1_024],
		];
	}

	/** @dataProvider get_limit_provider */
	public function test_get_limit(string $ini_value, int $expected): void
	{
		Functions\when('ini_get')->alias(
			static fn (string $option) => $option === 'memory_limit' ? $ini_value : '8M'
		);

		$this->assertSame($expected, Memory::get_limit());
	}

	public function test_get_limit_when_ini_get_returns_false(): void
	{
		Functions\when('ini_get')->alias(
			static fn (string $option) => $option === 'memory_limit' ? false : '8M'
		);

		$this->assertSame(1_073_741_824, Memory::get_limit());
	}
}
