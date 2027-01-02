<?php // lint >= 8.3

namespace RangeStrings;

use function is_int;
use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param numeric-string $numeric
	 * @param non-empty-string $nonEmpty
	 * @param 'a'|'b' $letter
	 */
	public function doFoo(string $s, string $numeric, string $nonEmpty, string $letter, int $step): void
	{
		// range('1', '3') is ['1', '2', '3'], range('1', '12') consists of integers and range('1.5', '3') of floats
		assertType('non-empty-list<(float|int|string)>', range($numeric, $numeric));
		assertType('non-empty-list<(float|int|string)>', range($s, $s));
		assertType('non-empty-list<(float|int|string)>', range($nonEmpty, $nonEmpty));
		assertType('non-empty-list<(float|int|string)>', range('a', $s)); // range('a', '12') starts with 0
		assertType('non-empty-list<(float|int|string)>', range($s, 'z', 2));

		assertType('non-empty-list<string>', range($letter, 'z', $step));

		foreach (range($s, $s) as $value) {
			if (is_int($value)) {
				assertType('int', $value);
			}
		}
	}

}
