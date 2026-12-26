<?php declare(strict_types = 1);

namespace AssignTargetWalkThrowPoints;

class FooException extends \Exception
{

}

class Foo
{

	public static int $p = 0;

	public string $s = '';

}

/** @throws FooException */
function throwingName(): string
{
	throw new FooException();
}

/** @throws FooException */
function throwingObject(): Foo
{
	throw new FooException();
}

function staticPropertyClass(): void
{
	try {
		throwingObject()::$p = 1;
	} catch (FooException $e) {
	}

	try {
		throwingObject()::$p += 1;
	} catch (FooException $e) {
	}

	try {
		throwingObject()::$p ??= 1;
	} catch (FooException $e) {
	}

	try {
		throwingObject()::${'p'} = 1;
	} catch (FooException $e) {
	}
}

function staticPropertyName(): void
{
	try {
		Foo::${throwingName()} = 1;
	} catch (FooException $e) {
	}

	try {
		Foo::${throwingName()} += 1;
	} catch (FooException $e) {
	}
}

function variableName(): void
{
	try {
		${throwingName()} = 'x';
	} catch (FooException $e) {
	}

	try {
		${throwingName()} .= 'x';
	} catch (FooException $e) {
	}

	try {
		${throwingName()} ??= 'x';
	} catch (FooException $e) {
	}

	try {
		${throwingName()}['k'] = 'x';
	} catch (FooException $e) {
	}

	try {
		${throwingName()}['k'] .= 'x';
	} catch (FooException $e) {
	}
}

function propertyName(Foo $foo): void
{
	try {
		$foo->{throwingName()} = 'x';
	} catch (FooException $e) {
	}

	try {
		$foo->{throwingName()} .= 'x';
	} catch (FooException $e) {
	}

	try {
		throwingObject()->s .= 'x';
	} catch (FooException $e) {
	}
}

/** @param list<int> $list */
function foreachTarget(array $list): void
{
	$a = [];
	try {
		foreach ($list as $a[throwingName()]) {
		}
	} catch (FooException $e) {
	}

	try {
		foreach ($list as $a[throwingName()] => $v) {
		}
	} catch (FooException $e) {
	}

	try {
		foreach ($list as throwingObject()::$p) {
		}
	} catch (FooException $e) {
	}

	try {
		foreach ($list as [${throwingName()}]) {
		}
	} catch (FooException $e) {
	}

	try {
		foreach ([] as $a[throwingName()]) {
		}
	} catch (FooException $e) {
	}
}
