<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug11217;

use function PHPStan\Testing\assertType;

enum Foo: int
{
	case A = 1;
	case B = 2;
}

/**
 * @property Foo $foo
 */
class TestImpl
{
	public Foo $foo;
}

function compareUnknownProperty(TestImpl $test): void
{
	assertType('false', Foo::A > $test->foo);
	assertType('false', Foo::A < $test->foo);
}

function compareAssignedProperty(TestImpl $test): void
{
	$test->foo = Foo::A;

	assertType('false', Foo::A > $test->foo);
	assertType('false', Foo::A < $test->foo);
}
