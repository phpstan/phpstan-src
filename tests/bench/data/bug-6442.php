<?php

/*
 * instructions: 26.55M
 * cycles: 42.08M
 * memory: 237.5KiB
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

