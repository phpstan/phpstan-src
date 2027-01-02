<?php declare(strict_types = 1);

/*
 * instructions: 31.50M
 * cycles: 48.99M
 * memory: 402.0KiB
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
