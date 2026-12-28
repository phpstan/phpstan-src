<?php // lint >= 8.0

namespace NullsafeReceiverEffectsTypes;

use function PHPStan\Testing\assertType;

class Foo
{

	public function doFoo(int $a = 0): int
	{
		return $a;
	}

}

/** @phpstan-impure */
function find(): ?Foo
{
	return rand(0, 1) === 1 ? new Foo() : null;
}

function assignedNull(): void
{
	($foo = null)?->doFoo();
	assertType('null', $foo);
}

/** @param array{Foo|null, Foo|null} $foos */
function incrementedOffset(array $foos): void
{
	$i = 0;
	$foos[$i++]?->doFoo();
	assertType('1', $i);
}

function shiftedArray(): void
{
	$foos = [find(), 'x'];
	array_shift($foos)?->doFoo();
	assertType("array{'x'}", $foos);
}

function reassignedVariable(): void
{
	$foo = 5;
	($foo = find())?->doFoo();
	assertType(Foo::class . '|null', $foo);
}

function argumentMightNotRun(): void
{
	$i = 0;
	find()?->doFoo($i++);
	assertType('0|1', $i);
}

function dynamicNameMightNotRun(?Foo $foo): void
{
	$i = 0;
	$foo?->{'a' . $i++};
	assertType('0|1', $i);
}
