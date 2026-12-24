<?php

namespace NestedForeachSameVariable;

use Exception;
use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param array<int, string> $strings
	 * @param list<int> $ints
	 */
	public function value(array $strings, array $ints): void
	{
		foreach ($strings as $item) {
			foreach ($ints as $item) {
			}
		}
		assertType('array<int, string>', $strings);

		foreach ($strings as $item) {
			foreach ([3] as $item) {
			}
		}
		assertType('array<int, string>', $strings);
	}

	/**
	 * @param array<int, string> $strings
	 */
	public function key(array $strings): void
	{
		foreach ($strings as $key => $string) {
			foreach ([3] as $key => $int) {
			}
		}
		assertType('array<int, string>', $strings);
	}

	/**
	 * @param array<int, int|string> $array
	 * @param list<int> $ints
	 */
	public function continueOuterLoop(array $array, array $ints): void
	{
		foreach ($array as $item) {
			foreach ($ints as $item) {
				if (rand(0, 1) === 1) {
					continue 2;
				}
			}

			throw new Exception();
		}
		assertType('array<int, int|string>', $array);
	}

	/**
	 * @param array<int, int|string> $first
	 * @param array<int, int|string> $second
	 */
	public function oneAfterAnother(array $first, array $second): void
	{
		foreach ($first as $item) {
			if (!is_int($item)) {
				throw new Exception();
			}
		}
		foreach ($second as $item) {
			if (!is_string($item)) {
				throw new Exception();
			}
		}
		assertType('array<int, int>', $first);
		assertType('array<int, string>', $second);
	}

}
