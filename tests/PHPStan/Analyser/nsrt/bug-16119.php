<?php // lint >= 8.0

namespace Bug16119;

use function PHPStan\Testing\assertType;

class A
{
	/**
	 * @template T
	 * @param (callable(A): T)|null $cb
	 * @return T|null
	 */
	public function run(?callable $cb)
	{
		return $cb === null ? null : $cb($this);
	}
}

class B
{
	/**
	 * @template T
	 * @param (callable(B): T)|null $cb
	 * @return T|null
	 */
	public function run(?callable $cb)
	{
		return $cb === null ? null : $cb($this);
	}
}

class C
{
	/**
	 * @template T
	 * @param (callable(C): T)|null $cb
	 * @return T|null
	 */
	public function run(?callable $cb)
	{
		return $cb === null ? null : $cb($this);
	}
}

/**
 * @template TValue
 */
class GenericBox
{
	/**
	 * @template TReturn
	 * @param (callable($this): TReturn)|null $cb
	 * @return TReturn|null
	 */
	public function when(?callable $cb)
	{
		return $cb === null ? null : $cb($this);
	}
}

function testUnionNullableCallable(A|B $u): void
{
	$result = $u->run(function ($x): int {
		assertType('Bug16119\\A|Bug16119\\B', $x);
		return 1;
	});
	assertType('1|null', $result);
}

function testThreeWayUnionNullableCallable(A|B|C $u): void
{
	$result = $u->run(function ($x): int {
		assertType('Bug16119\\A|Bug16119\\B|Bug16119\\C', $x);
		return 1;
	});
	assertType('1|null', $result);
}

/**
 * @param GenericBox<int>|GenericBox<string> $box
 */
function testGenericUnionNullableCallable(GenericBox $box): void
{
	$result = $box->when(function ($self): string {
		assertType('Bug16119\\GenericBox<int>|Bug16119\\GenericBox<string>', $self);
		return 'ok';
	});
	assertType("'ok'|null", $result);
}
