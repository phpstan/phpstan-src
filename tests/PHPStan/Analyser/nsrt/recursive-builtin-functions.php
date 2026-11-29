<?php // lint >= 8.0

declare(strict_types = 1);

namespace RecursiveBuiltinFunctions;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param array<string, int|array<string, float|array<string, bool>>> $nested
	 * @param array<string, int> $flat
	 * @param array<string, mixed> $mixedValues
	 */
	public function walk(array $nested, array $flat, array $mixedValues): void
	{
		array_walk_recursive($nested, function ($value, $key): void {
			assertType('bool|float|int', $value);
			assertType('string', $key);
		});
		array_walk_recursive($flat, function ($value, $key): void {
			assertType('int', $value);
			assertType('string', $key);
		});
		$constant = [1, [2, ['x' => 'y']]];
		array_walk_recursive($constant, function ($value, $key): void {
			assertType("1|2|'y'", $value);
			assertType("0|1|'x'", $key);
		});
		array_walk_recursive($mixedValues, function ($value): void {
			assertType('mixed~array', $value);
		});
		array_walk_recursive($nested, function ($value, $key, $arg): void {
			assertType("'extra'", $arg);
		}, 'extra');
	}

	/**
	 * @param array<string, int|array<string, int>> $nested
	 * @param array<string, int> $flat
	 * @param array<string, mixed> $mixedValues
	 */
	public function filter(array $nested, array $flat, array $mixedValues, mixed $mixed): void
	{
		// nested arrays are filtered at every depth and kept
		assertType('array<string, __recursive<array<int|string, __recursion|int>>|int>', filter_var($nested, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY));
		assertType('array<string, __recursive<array<int|string, __recursion|int>>|int>', filter_var($nested, FILTER_VALIDATE_INT, FILTER_FORCE_ARRAY));
		assertType('array<string, int>', filter_var($flat, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY));
		// an array of mixed and mixed are left as they were
		assertType('array<string, int|false>', filter_var($mixedValues, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY));
		assertType('array<int|false>|false', filter_var($mixed, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY));
	}

}
