<?php // lint >= 8.1

namespace ArrayLiteralNextIndexOfGeneralArray;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param array<string, int> $map
	 * @param array{int, int} $pair
	 * @param array{0?: int} $optional
	 * @param array<int|string, int> $general
	 */
	public function doFoo(array $map, array $pair, array $optional, array $general): void
	{
		assertType('non-empty-array<0|1|string, int>', [...$map, ...$pair]);
		assertType('non-empty-array<0|1|string, int>', [...$map, 1, 2]);
		assertType('array<0|string, int>', [...$map, ...$optional]);
		assertType('non-empty-array<0|1|string, int>', [...$map, ...$optional, 1]);
		assertType('non-empty-array<5|6|string, int>', [...$map, 5 => 1, 2]);
		assertType('non-empty-array<int|string, int>', [...$general, 1, 2]);

		foreach ([...$map, 1, 2] as $key => $value) {
			if ($key === 1) {
				assertType('int', $value);
			}
		}
	}

}
