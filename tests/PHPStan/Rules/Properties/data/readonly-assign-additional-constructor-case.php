<?php // lint >= 8.1

declare(strict_types = 1);

namespace ReadonlyAssignAdditionalConstructorCase;

class TestCase
{

	private readonly int $foo;

	protected function setUp(): void
	{
		$this->foo = 1;
	}

}
