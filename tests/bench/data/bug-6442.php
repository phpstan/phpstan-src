<?php

/*
 * instructions: 26.50M
 * cycles: 41.87M
 * memory: 238.3KiB
 */

namespace Bug6442;

trait T
{
	public function x(): void
	{
		\PHPStan\dumpType(parent::class);
	}
}

class A {}

class B extends A
{
	use T;
}

$a = new class() extends B
{
	use T;
};

