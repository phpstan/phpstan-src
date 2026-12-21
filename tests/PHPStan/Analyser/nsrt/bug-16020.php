<?php declare(strict_types = 1);

namespace Bug16020;

use function PHPStan\Testing\assertType;

abstract class Parent_
{
	public int $a = 0;
	protected string $b = '';
	private bool $c = false;
	public int $redeclared = 0;
}

final class Child2 extends Parent_
{
	private int $c = 0;
	public int $redeclared = 1;

	public function doFoo(): void
	{
		assertType("array{a: int, '\0*\0b': string, redeclared: int, '\0Bug16020\\Child2\0c': int, '\0Bug16020\\Parent_\0c': bool}", (array) $this);
	}
}
