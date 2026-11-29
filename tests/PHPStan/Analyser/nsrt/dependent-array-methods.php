<?php

namespace DependentArrayMethods;

use function PHPStan\Testing\assertType;

interface Foo {}
class Bar implements Foo {}
class Baz implements Foo {}

/**
 * What keeps each key with its value gives the value of the key's type; what does not is what it is
 * for the array whose template stands for its bound.
 *
 * @phpstan-type Config array{host: string, port: int, ...<int, float>}
 */
class Test
{

	/**
	 * @param array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]> $c
	 * @param 'a'|'b' $ab
	 */
	public function offsets(array $c, string $ab, string $s, int $i): void
	{
		assertType("array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]>", $c);
		assertType('int', $c['a']);
		assertType('string', $c['b']);
		assertType('int|string', $c[$ab]);
		assertType('bool|int|string', $c[$s]);
		assertType('*ERROR*', $c[$i]);
		assertType('int|null', $c['a'] ?? null);
	}

	/**
	 * @param class-string-map<T of Foo, list<T>> $m
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param class-string<Bar>|class-string<Baz> $barOrBaz
	 * @template T of Foo
	 */
	public function classStringOffsets(array $m, string $class, string $tClass, string $barOrBaz): void
	{
		assertType('class-string-map<T of DependentArrayMethods\\Foo, list<T>>', $m);
		assertType('list<DependentArrayMethods\Bar>', $m[Bar::class]);
		assertType('list<DependentArrayMethods\Foo>', $m[$class]);
		assertType('list<T of DependentArrayMethods\Foo (method DependentArrayMethods\Test::classStringOffsets(), argument)>', $m[$tClass]);
		// list<T> only gives what T is, so a list of either class is what it may be
		assertType('list<DependentArrayMethods\Bar|DependentArrayMethods\Baz>', $m[$barOrBaz]);
		assertType('DependentArrayMethods\Bar|null', $m[Bar::class][0] ?? null);
	}

	/**
	 * @param array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]> $c
	 * @param class-string-map<T of Foo, list<T>> $m
	 */
	public function whatDoesNotKeepKeysWithValues(array $c, array $m): void
	{
		assertType("array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]>", $c);
		assertType('class-string-map<T of DependentArrayMethods\\Foo, list<T>>', $m);
		assertType("list<'a'|'b'|'c'>", array_keys($c));
		assertType('list<bool|int|string>', array_values($c));
		assertType('list<class-string<DependentArrayMethods\Foo>>', array_keys($m));
		assertType('list<list<DependentArrayMethods\Foo>>', array_values($m));
		assertType("'a'|'b'|'c'|null", array_key_first($c));
		assertType('class-string<DependentArrayMethods\Foo>|null', array_key_last($m));
		assertType("'a'|'b'|'c'|false", array_search(1, $c, true));
		assertType('int<0, max>', count($c));
		assertType("'a'|'b'|'c'", array_rand($c));
		assertType('bool|int|string', current($c));
		assertType("'a'|'b'|'c'|null", key($c));
		assertType("array<'a'|'b'|'c', bool|int|string>", array_map(static fn ($v) => $v, $c));
		assertType("array<'a'|'b'|'c', int<min, -1>|int<1, max>|non-falsy-string|true>", array_filter($c));
		assertType("array<'a'|'b'|'c', bool|int|string>", array_slice($c, 1));
		assertType("array<'a'|'b'|'c', bool|int|string>", array_reverse($c));
		assertType('list<DependentArrayMethods\Foo>', array_column($m, 0));

		foreach ($c as $k => $v) {
			assertType("'a'|'b'|'c'", $k);
			assertType('bool|int|string', $v);
		}
	}

	/**
	 * @param array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]> $c
	 */
	public function pop(array $c): void
	{
		assertType("array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]>", $c);
		assertType('bool|int|string|null', array_pop($c));
		assertType("array<'a'|'b'|'c', bool|int|string>", $c);
	}

	/**
	 * @param class-string-map<T of Foo, list<T>> $m
	 */
	public function shift(array $m): void
	{
		assertType('class-string-map<T of DependentArrayMethods\\Foo, list<T>>', $m);
		assertType('list<DependentArrayMethods\Foo>|null', array_shift($m));
		assertType('array<class-string<DependentArrayMethods\Foo>, list<DependentArrayMethods\Foo>>', $m);
	}

	/**
	 * @param array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]> $c
	 * @param 'a'|'b' $ab
	 */
	public function narrowing(array $c, string $ab): void
	{
		assertType("array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]>", $c);
		if (isset($c['a'])) {
			assertType('int', $c['a']);
			assertType('string', $c['b']);
		}
		if (array_key_exists($ab, $c)) {
			assertType('int|string', $c[$ab]);
		}
		if ($c !== []) {
			assertType('bool|int|string', reset($c));
		}
	}

	/**
	 * @param array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]> $c
	 */
	public function writes(array $c): void
	{
		assertType("array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]>", $c);
		$c['a'] = 5;
		assertType("non-empty-array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]>&hasOffsetValue('a', 5)", $c);
		assertType('5', $c['a']);
		assertType('string', $c['b']);

		// a value the key does not take leaves the array of the bound
		$c['b'] = 5;
		assertType("non-empty-array<'a'|'b'|'c', bool|int|string>&hasOffsetValue('a', 5)&hasOffsetValue('b', 5)", $c);
		assertType('5', $c['b']);
		assertType('bool|int|string', $c['c']);
	}

	/**
	 * @param array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]> $c
	 */
	public function unsets(array $c): void
	{
		assertType("array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]>", $c);
		unset($c['a']);
		assertType("array<K of 'a'|'b'|'c', array{a: int, b: string, c: bool}[K]>", $c);
		assertType('string', $c['b']);
	}

	/**
	 * @param class-string-map<T of Foo, list<T>> $m
	 */
	public function nestedWrite(array $m): void
	{
		assertType('class-string-map<T of DependentArrayMethods\\Foo, list<T>>', $m);
		$m[Bar::class][] = new Bar();
		assertType('non-empty-list<DependentArrayMethods\Bar>', $m[Bar::class]);
		assertType('list<DependentArrayMethods\Baz>', $m[Baz::class]);

		$m[] = 1;
		assertType("non-empty-array<class-string<DependentArrayMethods\Foo>|int, 1|list<DependentArrayMethods\Foo>>&hasOffsetValue('DependentArrayMethods\\\\Bar', non-empty-list<DependentArrayMethods\Bar>)", $m);
	}

	/**
	 * @param array<K of key-of<Config>|int, Config[K]> $config
	 */
	public function keyOfWithInt(array $config, int $i, string $s): void
	{
		assertType("array<K of 'host'|'port'|int, array{host: string, port: int, ...<int, float>}[K]>", $config);
		assertType('string', $config['host']);
		assertType('int', $config['port']);
		assertType('float', $config[3]);
		assertType('float', $config[$i]);
		// a numeric string is an int key
		assertType('float|int|string', $config[$s]);

		foreach ($config as $k => $v) {
			assertType("'host'|'port'|int", $k);
			assertType('float|int|string', $v);
		}
	}

	/**
	 * @param array{a: bool, ...<K of key-of<Config>|int, Config[K]>} $shape
	 * @param array{a: bool, ...<K of 'b'|'c', list<K>>} $finite
	 */
	public function unsealedShape(array $shape, array $finite, int $i, string $s): void
	{
		assertType("array{a: bool, ...<K of 'host'|'port'|int, array{host: string, port: int, ...<int, float>}[K]>}", $shape);
		assertType('bool', $shape['a']);
		assertType('string', $shape['host']);
		assertType('int', $shape['port']);
		assertType('float', $shape[5]);
		assertType('float', $shape[$i]);
		assertType('bool|int|string', $shape[$s]);

		$shape['host'] = 'y';
		assertType("array{a: bool, host: 'y', ...<K of 'host'|'port'|int, array{host: string, port: int, ...<int, float>}[K]>}", $shape);
		assertType('int', $shape['port']);

		// the few extra keys there may be are written out
		assertType("array{a: bool, b?: list<'b'>, c?: list<'c'>}", $finite);
	}

}
