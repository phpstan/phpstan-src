<?php

namespace AppendAfterOptionalKey;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param array{5?: string} $five
	 * @param array{0?: string, 3?: string} $zeroAndThree
	 * @param array{a?: int} $stringKey
	 * @param list{0?: int, 1?: int} $list
	 */
	public function doFoo(array $five, array $zeroAndThree, array $stringKey, array $list, bool $b): void
	{
		$a = $five;
		$a[] = 1;
		assertType('non-empty-array{5?: string, 0?: 1, 6?: 1}', $a);
		assertType('bool', isset($a[0]));

		$a = $zeroAndThree;
		$a[] = 1;
		assertType('non-empty-array{0?: 1|string, 3?: string, 1?: 1, 4?: 1}', $a);

		$a = $stringKey;
		if ($b) {
			$a[1] = 0;
		}
		$a[] = 1;
		assertType('non-empty-array{a?: int, 1?: 0, 0?: 1, 2?: 1}', $a);

		$a = $stringKey;
		$a[] = 1;
		assertType('array{a?: int, 0: 1}', $a);

		$a = $list;
		$a[] = 'a';
		assertType("list{0: 'a'|int, 1?: 'a'|int, 2?: 'a'}", $a);
	}

	public function unsetKeepsNextIndex(): void
	{
		$a = [1, 2, 3];
		unset($a[2]);
		$a[] = 4;
		assertType('array{0: 1, 1: 2, 3: 4}', $a);
	}

}
