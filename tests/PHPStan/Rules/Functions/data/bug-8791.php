<?php declare(strict_types = 1);

namespace Bug8791;

/**
 * @template V of object
 */
interface Foo {};

/**
 * @template V of object
 * @implements Foo<V>
 */
class Bar implements Foo {}

/**
 * @template T of object
 * @param class-string<T> $class
 * @return Foo<T>
 */
function a(string $class): Foo
{
	/** @var Bar<T> */
	$bar = new Bar();
	return b($bar);
}

/**
 * @template T of Foo
 * @param T $foo
 * @return T
 */
function b(Foo $foo): Foo
{
	return $foo;
}
