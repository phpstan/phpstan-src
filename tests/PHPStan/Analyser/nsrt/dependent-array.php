<?php

namespace DependentArray;

use function PHPStan\Testing\assertType;

interface Foo {}
class Bar implements Foo {}
class Baz implements Foo {}

/** @template T */
interface Repo {}

class Test
{

	/** @var class-string-map<T of Foo, T> */
	public array $map = [];

	/** @var class-string-map<T, Repo<T>> */
	public array $repos = [];

	/**
	 * @param array<K of 'a'|'b', array{a: int, b: string}[K]> $config
	 * @param non-empty-array<K of 'a'|'b', list<K>> $lists
	 * @param class-string<Foo> $class
	 */
	public function doFoo(array $config, array $lists, string $class): void
	{
		assertType('DependentArray\Bar', $this->map[Bar::class]);
		assertType('DependentArray\Baz', $this->map[Baz::class]);
		assertType('DependentArray\Foo', $this->map[$class]);
		assertType('DependentArray\Repo<DependentArray\Bar>', $this->repos[Bar::class]);
		assertType('int', $config['a']);
		assertType('string', $config['b']);
		assertType("list<'a'>", $lists['a']);

		foreach ($this->map as $k => $v) {
			assertType('class-string<DependentArray\Foo>', $k);
			assertType('DependentArray\Foo', $v);
		}
		foreach ($config as $k => $v) {
			assertType("'a'|'b'", $k);
			assertType('int|string', $v);
		}
	}

}

/**
 * @param class-string-map<T of Foo, T> $map
 * @param class-string-map<T, list<T>> $unbounded
 * @param array<K of 'a'|'b', list<K>> $lists
 * @param array<class-string<Foo>, Foo> $plain
 */
function describesTheDeclaration(array $map, array $unbounded, array $lists, array $plain): void
{
	assertType('class-string-map<T of DependentArray\\Foo, T>', $map);
	assertType('class-string-map<T of object, list<T>>', $unbounded);
	assertType("array<K of 'a'|'b', list<K>>", $lists);
	assertType('array<class-string<DependentArray\\Foo>, DependentArray\\Foo>', $plain);
	assertType('DependentArray\\Foo', $plain[Bar::class]);
}

/**
 * The T of the callable is not declared by the array, which is an ordinary array.
 *
 * @param callable<T of Foo>(array<class-string<T>, T>): T $callback
 */
function templateOfAnotherTypeInTheKey(callable $callback): void
{
	assertType('DependentArray\\Bar', $callback([Bar::class => new Bar()]));
	assertType('DependentArray\\Bar|DependentArray\\Baz', $callback([Bar::class => new Baz()]));
}

