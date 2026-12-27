<?php

namespace ArrayShapeKeyOrderIdentical;

use function PHPStan\Testing\assertType;

class Foo
{

	/** @param array{k: 1, l: 2} $shape */
	public function phpDocShape(array $shape): void
	{
		assertType('bool', $shape === ['k' => 1, 'l' => 2]);
		assertType('bool', $shape === ['l' => 2, 'k' => 1]);
		assertType('bool', ['l' => 2, 'k' => 1] === $shape);
		assertType('false', $shape === ['k' => 1, 'l' => 3]);
		assertType('bool', in_array(['l' => 2, 'k' => 1], [$shape], true));
		assertType('false', in_array(['l' => 3, 'k' => 1], [$shape], true));
	}

	/** @param array{k: array{a: 1, b: 2}} $shape */
	public function nestedPhpDocShape(array $shape): void
	{
		assertType('bool', $shape === ['k' => ['b' => 2, 'a' => 1]]);
		assertType('false', $shape === ['k' => ['b' => 1, 'a' => 1]]);
	}

	public function eitherKeyOrder(bool $b): void
	{
		$same = $b ? [1 => 'a', 0 => 'b'] : [0 => 'b', 1 => 'a'];
		assertType('bool', $same === ['b', 'a']);
		assertType('bool', $same === [1 => 'a', 0 => 'b']);
		assertType('false', $same === ['b', 'c']);
	}

	public function knownKeyOrder(): void
	{
		$shape = ['k' => 1, 'l' => 2];
		assertType('true', $shape === ['k' => 1, 'l' => 2]);
		assertType('false', $shape === ['l' => 2, 'k' => 1]);
	}

}
