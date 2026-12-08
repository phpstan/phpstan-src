<?php // lint >= 8.1

namespace {

	// array_all()/array_any() are PHP 8.4 functions: declare them for older
	// runtimes so this test (and the mutation tests relying on it) still runs.
	if (!function_exists('array_any')) {
		/**
		 * @param array<mixed> $array
		 * @param callable $callback
		 */
		function array_any(array $array, callable $callback): bool
		{
			foreach ($array as $key => $value) {
				if ($callback($value, $key)) {
					return true;
				}
			}

			return false;
		}
	}

}

namespace ArrayAny
{

use DateTime;

use function PHPStan\Testing\assertType;

class Foo {

	/**
	 * array_any true means at least one element matches (so the array is
	 * non-empty); false means no element matches, narrowing every element by
	 * the predicate being falsey.
	 *
	 * @param array<mixed> $array
	 */
	public function test1($array) {
		if (array_any($array, fn ($value) => $value === null)) {
			assertType("non-empty-array<mixed>", $array);
		} else {
			assertType("array<mixed~null>", $array);
		}
		assertType("array<mixed>", $array);
	}

	/**
	 * @param array<mixed> $array
	 */
	public function test2($array) {
		if (array_any($array, fn ($value) => is_int($value))) {
			assertType("non-empty-array<mixed>", $array);
		} else {
			assertType("array<mixed~int>", $array);
		}
		assertType("array<mixed>", $array);
	}

	/**
	 * The dual of `!is_null` for array_all: `!array_any(... === null)` narrows
	 * away null.
	 *
	 * @param array<mixed> $array
	 */
	public function testNegated($array) {
		if (!array_any($array, fn ($value) => $value === null)) {
			assertType("array<mixed~null>", $array);
		}
	}

	/**
	 * @param array<mixed> $array
	 */
	public function testKey($array) {
		if (array_any($array, fn ($value, $key) => is_string($key))) {
			assertType("non-empty-array<mixed>", $array);
		} else {
			assertType("array<int, mixed>", $array);
		}
	}

	/**
	 * @param list<mixed> $array
	 */
	public function testList($array) {
		if (array_any($array, fn ($value, $key) => is_string($key))) {
			assertType("non-empty-list<mixed>", $array);
		} else {
			assertType("list<mixed>", $array);
		}
	}

	/**
	 * @param non-empty-array<mixed> $array
	 */
	public function testNonEmpty($array) {
		if (array_any($array, fn ($value) => is_int($value))) {
			assertType("non-empty-array<mixed>", $array);
		} else {
			assertType("non-empty-array<mixed~int>", $array);
		}
	}

	/**
	 * First-class callable predicate, narrowing on the falsey side.
	 *
	 * @param array<int|string> $array
	 */
	public function testFirstClassCallable($array) {
		if (!array_any($array, self::isIntValue(...))) {
			assertType("array<string>", $array);
		}
	}

	/**
	 * Constant-string callable predicate, narrowing on the falsey side.
	 *
	 * @param array<int|string> $array
	 */
	public function testStringCallable($array) {
		if (!array_any($array, '\ArrayAny\isIntValue')) {
			assertType("array<string>", $array);
		}
	}

	/**
	 * @phpstan-assert-if-true int $value
	 */
	public static function isIntValue(mixed $value, int|string $key): bool {
		return is_int($value);
	}

	/**
	 * @param array<mixed> $array
	 */
	public function testAssertIfTrue($array) {
		if (!array_any($array, fn ($value) => $value instanceof DateTime)) {
			assertType("array<mixed~DateTime>", $array);
		}
	}

	/**
	 * Optional offsets that would match are dropped; required offsets that
	 * cannot fail make the whole shape impossible.
	 *
	 * @param array{a?: int, b: string} $array
	 */
	public function testShapeOptionalDropped($array) {
		if (!array_any($array, fn ($value) => is_int($value))) {
			assertType("array{b: string}", $array);
		}
	}

	/**
	 * @param array{a: int, b: string} $array
	 */
	public function testShapeRequiredImpossible($array) {
		if (!array_any($array, fn ($value) => is_int($value))) {
			assertType("*NEVER*", $array);
		}
	}

	/**
	 * Strict `=== false` comparison. The else branch is the truthy result of
	 * array_any() (at least one match, so the array is non-empty); it exercises
	 * the falsey-but-not-false type-specifier context.
	 *
	 * @param array<mixed> $array
	 */
	public function testStrictFalseComparison($array) {
		if (array_any($array, fn ($value) => $value === null) === false) {
			assertType("array<mixed~null>", $array);
		} else {
			assertType("non-empty-array<mixed>", $array);
		}
		assertType("array<mixed>", $array);
	}

	/**
	 * @param list{int|string, int|string} $array
	 */
	public function testListShapeKeepsItsKeyOrder(array $array) {
		if (!array_any($array, fn ($value) => is_string($value))) {
			assertType("array{int, int}", $array);
			assertType("true", array_is_list($array));
		}
	}

	/**
	 * @param array<int>|non-empty-array<string> $union
	 * @param list<int> $list
	 * @param list<string> $strings
	 */
	public function testNoElementNarrowing(array $union, array $list, array $strings) {
		if (!array_any($union, fn ($value) => is_int($value))) {
			assertType("array<int>|non-empty-array<string>", $union);
		}
		if (!array_any($list, fn (float $value) => is_int($value))) {
			assertType("list<int>", $list);
		}
		if (!array_any($strings, fn ($value) => ($value = trim($value)) !== '')) {
			assertType("list<string>", $strings);
		}
	}

}

/**
 * @phpstan-assert-if-true int $value
 */
function isIntValue(mixed $value, int|string $key): bool {
	return is_int($value);
}

}
