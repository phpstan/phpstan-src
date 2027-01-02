<?php // lint >= 8.0

namespace BranchProvenByUnionMember;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param \Countable|int $a
	 * @param \Traversable<int, int>|string $b
	 */
	public function doFoo($a, $b, bool $c): void
	{
		if ($c) {
			$v = $a;
			$x = 1;
		} else {
			$v = $b;
			$x = 2;
		}

		if (is_int($v)) {
			assertType('1', $x);
		}
		if (is_string($v)) {
			assertType('2', $x);
		}
		if ($v instanceof \Countable) {
			assertType('1|2', $x);
		}
	}

}
