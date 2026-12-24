<?php

namespace RangeNumericString;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param numeric-string $a
	 * @param numeric-string $b
	 */
	public function doFoo(
		string $a,
		string $b
	): void
	{
		if (PHP_VERSION_ID >= 80300) {
			// range('1', '3') is ['1', '2', '3']
			assertType('non-empty-list<(float|int|string)>', range($a, $b));
		} else {
			assertType('non-empty-list<float|int>', range($a, $b));
		}

		if (PHP_VERSION_ID >= 80200) {
			assertType('non-empty-list<(float|int|string)>', range($a, $b));
		}
	}

	/**
	 * @param ''|'a' $letterOrEmpty
	 */
	public function doBar(string $s, string $letterOrEmpty, int $step): void
	{
		if (PHP_VERSION_ID < 80300) {
			assertType('non-empty-list<(float|int|string)>', range($s, $s));
		}

		// range('', 'z') is [0]
		assertType('non-empty-list<(float|int|string)>', range($letterOrEmpty, 'z', $step));
	}

}
