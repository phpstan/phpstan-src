<?php // lint >= 8.1

declare(strict_types = 1);

namespace UnionReceiverFirstClassCallable;

use Closure;

class Foo
{
}

class A
{
	public function take(Foo $x, Closure $y): void
	{
	}
}

class B
{
	public function take(Closure $x, Foo $y): void
	{
	}
}

function test(A|B $ab): void
{
	// a non-final Foo might be callable, but no Closure is a Foo,
	// so no argument suits both members' parameters
	$take = $ab->take(...);
	$take(new Foo(), static function (): void {
	});
}
