<?php declare(strict_types = 1);

/*
 * instructions: 31.57M
 * cycles: 49.21M
 * memory: 481.2KiB
 */

namespace Bug7214;

trait foo {
	public function getFoo()
	{
		return new class {
			use foo;
		};
	}
}

class HelloWorld
{
	use foo;
}

function(): void {
	var_dump((new HelloWorld())->getFoo()->getFoo());
};
