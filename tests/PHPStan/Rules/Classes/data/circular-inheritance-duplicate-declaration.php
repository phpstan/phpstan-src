<?php declare(strict_types = 1);

namespace CircularInheritanceDuplicateDeclaration;

if (PHP_VERSION_ID > 80000) {
	class Foo extends Bar
	{

	}
} else {
	class Foo
	{

	}
}

class Bar extends Foo
{

}

if (PHP_VERSION_ID > 80000) {
	interface FooInterface extends BarInterface
	{

	}
} else {
	interface FooInterface
	{

	}
}

interface BarInterface extends FooInterface
{

}

if (PHP_VERSION_ID > 80000) {
	trait FooTrait
	{

		use BarTrait;

	}
} else {
	trait FooTrait
	{

	}
}

trait BarTrait
{

	use FooTrait;

}
