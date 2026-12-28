<?php // lint >= 8.0

namespace NullsafeReceiverEffects;

class Foo
{

	public ?Foo $next = null;

	public int $value = 1;

	public function doFoo(int $a = 0): int
	{
		return $a;
	}

}

function find(): ?Foo
{
	return rand(0, 1) === 1 ? new Foo() : null;
}

function assignedInReceiver(): void
{
	($foo = find())?->doFoo();
	echo $foo === null;
}

function assignedInReceiverOfChain(): void
{
	($foo = find())?->next?->doFoo();
	echo $foo === null;
}

function assignedNullInReceiver(): void
{
	($foo = null)?->doFoo($a = 1);
	echo $foo === null;
	echo $a;
}

function assignedInArgument(): void
{
	($foo = find())?->doFoo($a = 1);
	echo $foo === null;
	echo $a;
}

function dynamicPropertyName(?Foo $foo): void
{
	echo $foo?->{$name = 'value'};
	echo $name;
}

function dynamicPropertyNameOnNull(): void
{
	$foo = null;
	echo $foo?->{$name = 'value'};
	echo $name;
}

function dynamicPropertyNameOnNonNullable(Foo $foo): void
{
	echo $foo?->{$name = 'value'};
	echo $name;
}
