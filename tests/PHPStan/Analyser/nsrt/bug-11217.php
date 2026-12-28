<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug11217;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

enum Foo: int
{
	case A = 1;
	case B = 2;
}

enum Bar: int
{
	case A = 1;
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
	assertNativeType('Bug11217\Foo::A', Foo::A);
	assertNativeType('Bug11217\Foo', $test->foo);
	assertNativeType('false', Foo::A > $test->foo);
	assertNativeType('false', Foo::A < $test->foo);
	assertType('false', Foo::A > $test->foo);
	assertType('false', Foo::A < $test->foo);
}

function compareAssignedProperty(TestImpl $test): void
{
	$test->foo = Foo::A;

	assertType('false', Foo::A > $test->foo);
	assertType('false', Foo::A < $test->foo);
}

function compareCrossEnums(Bar $bar, \stdClass $object): void
{
	assertType('false', Foo::A > $bar);
	assertType('false', Foo::A < $bar);
	assertType('false', Foo::A > $object);
	assertType('false', Foo::A < $object);
}

function compareBoolean(bool $value): void
{
	assertType('false', Foo::A < $value);
	assertType('false', $value > Foo::A);
	assertNativeType('false', Foo::A < $value);
	assertNativeType('false', $value > Foo::A);
}

/** @property Foo::A $foo */
class NarrowedProperty
{
	public Foo $foo;
}

function compareNarrowedProperty(NarrowedProperty $test): void
{
	assertType('Bug11217\Foo::A', $test->foo);
	assertNativeType('Bug11217\Foo', $test->foo);
	assertNativeType('false', Foo::A > $test->foo);
	assertNativeType('false', Foo::A < $test->foo);
}

/** @property Foo::A $foo */
class InaccessibleProperty
{
	protected Foo $foo;

	public function __get(string $name): mixed
	{
		return null;
	}
}

function compareInaccessibleProperty(InaccessibleProperty $test): void
{
	assertType('Bug11217\Foo::A', $test->foo);
	assertNativeType('mixed', $test->foo);
}
