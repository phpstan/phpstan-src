<?php declare(strict_types = 1);

namespace StaticPropertyAssignClassExprScope;

use function PHPStan\Testing\assertType;

class Foo
{

	public static int $p = 0;

	public static ?int $n = null;

}

function assign(): void
{
	($foo = new Foo())::$p = 1;
	assertType('StaticPropertyAssignClassExprScope\Foo', $foo);
}

function assignOp(): void
{
	($foo = new Foo())::$p += 1;
	assertType('StaticPropertyAssignClassExprScope\Foo', $foo);
}

function coalesceAssign(): void
{
	($foo = new Foo())::$n ??= 1;
	assertType('StaticPropertyAssignClassExprScope\Foo', $foo);
}

function dynamicName(): void
{
	($foo = new Foo())::${$name = 'p'} = 1;
	assertType('StaticPropertyAssignClassExprScope\Foo', $foo);
	assertType('\'p\'', $name);
}

function nameSeesClass(): void
{
	($foo = new Foo())::${$name = get_class($foo)} = 1;
	assertType('class-string<StaticPropertyAssignClassExprScope\\Foo>', $name);
}
