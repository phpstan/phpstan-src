<?php // lint >= 8.1

namespace NullsafeNeverReturning;

class Foo
{

	public int $value = 1;

	public function doFoo(int $a = 0): int
	{
		return $a;
	}

}

function stop(): never
{
	exit;
}

function receiverOfMethodCall(): void
{
	(stop())?->doFoo();
	echo 'unreachable';
}

function receiverOfPropertyFetch(): void
{
	$value = (stop())?->value;
	echo 'unreachable';
}

function argumentOnNonNullable(Foo $foo): void
{
	$foo?->doFoo(stop());
	echo 'unreachable';
}

function nameOnNonNullable(Foo $foo): void
{
	$value = $foo?->{stop()};
	echo 'unreachable';
}

function argumentOnNullable(?Foo $foo): void
{
	$foo?->doFoo(stop());
	echo 'reachable';
}

function nameOnNullable(?Foo $foo): void
{
	$value = $foo?->{stop()};
	echo 'reachable';
}

function argumentOnNull(): void
{
	$foo = null;
	$foo?->doFoo(stop());
	echo 'reachable';
}
