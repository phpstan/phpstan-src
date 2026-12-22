<?php

/*
 * instructions: 26.49M
 * cycles: 41.93M
 * memory: 206.7KiB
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

