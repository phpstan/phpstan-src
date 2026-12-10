<?php declare(strict_types = 1);

namespace ClassConstantClassNameString;

class Foo
{

	public const EXISTING = 1;

	private const SECRET = 2;

}

class Bar
{

	public const EXISTING = 3;

}

function constantString(): void
{
	$class = Foo::class;
	echo $class::EXISTING;
	echo $class::MISSING;
	echo $class::SECRET;
	echo 'ClassConstantClassNameString\Foo'::MISSING;
}

/** @param class-string<Foo> $class */
function classString(string $class): void
{
	echo $class::EXISTING;
	echo $class::MISSING;
}

function constantStringUnion(bool $flag): void
{
	$class = $flag ? Foo::class : Bar::class;
	echo $class::EXISTING;
	echo $class::SECRET;
}

/** @param class-string $class */
function unknownClass(string $class, string $string): void
{
	echo $class::MISSING;
	echo $string::MISSING;
}

/** @param class-string<Foo> $class */
function definedGuard(string $class): void
{
	if (defined($class . '::OPTIONAL')) {
		echo $class::OPTIONAL;
	}
	echo $class::OPTIONAL;
}
