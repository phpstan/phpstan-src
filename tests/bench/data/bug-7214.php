<?php declare(strict_types = 1);

/*
 * instructions: 31.55M
 * cycles: 48.93M
 * memory: 401.2KiB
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
