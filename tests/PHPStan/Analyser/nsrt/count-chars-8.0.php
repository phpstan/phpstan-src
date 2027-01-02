<?php // lint >= 8.0

namespace CountChars;

use function PHPStan\Testing\assertType;

class Y {
	const ABC = 'abcdef';

	function doFoo(): void {
		assertType('array<int, int>', count_chars(self::ABC));
		assertType('array<int, int>', count_chars(self::ABC, 0));
		assertType('array<int, int>', count_chars(self::ABC, 1));
		assertType('array<int, int>', count_chars(self::ABC, 2));

		assertType('string', count_chars(self::ABC, 3));
		assertType('string', count_chars(self::ABC, 4));

		assertType('string', count_chars(self::ABC, -1));
		assertType('string', count_chars(self::ABC, 5));
	}

	function unknownMode(int $mode): void {
		assertType('array<int, int>|string', count_chars(self::ABC, $mode));
	}

	/** @param 0|3 $mode */
	function arrayOrStringMode(int $mode): void {
		assertType('array<int, int>|string', count_chars(self::ABC, $mode));
	}

	/** @param 2|4 $mode */
	function arrayOrStringMode2(int $mode): void {
		assertType('array<int, int>|string', count_chars(self::ABC, $mode));
	}

	/** @param 2|5 $mode */
	function arrayOrInvalidMode(int $mode): void {
		assertType('array<int, int>', count_chars(self::ABC, $mode));
	}
}
