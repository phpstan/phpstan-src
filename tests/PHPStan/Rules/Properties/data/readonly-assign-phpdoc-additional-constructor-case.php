<?php declare(strict_types = 1);

namespace ReadonlyAssignPhpDocAdditionalConstructorCase;

class TestCase
{

	/**
	 * @var int
	 * @readonly
	 */
	private $foo;

	protected function setUp(): void
	{
		$this->foo = 1;
	}

}
