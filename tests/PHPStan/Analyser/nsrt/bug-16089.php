<?php declare(strict_types = 1);

namespace Bug16089;

use Exception;
use function PHPStan\Testing\assertType;

class Foo
{

	public const KEY = 'foo';

}

class Bar extends Foo
{

	public const KEY = 'bar';

}

final class Baz
{

	public const KEY = 'baz';

}

/**
 * @template T of Foo
 * @param T $object
 * @return array{T::KEY: int}
 */
function constantInKey(Foo $object): array
{
	throw new Exception();
}

/**
 * @template T of Baz
 * @param T $object
 * @return array{T::KEY: int}
 */
function finalBound(Baz $object): array
{
	throw new Exception();
}

function test(Foo $foo, Bar $bar, Baz $baz): void
{
	assertType('array{foo: int}', constantInKey($foo));
	assertType('array{bar: int}', constantInKey($bar));
	assertType('array{baz: int}', finalBound($baz));
}
