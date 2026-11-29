<?php

namespace DependentArrayAccepts;

interface Foo {}
class Bar implements Foo {}
class Baz implements Foo {}

/**
 * @phpstan-type Config array{host: string, port: int, ...<int, float>}
 */
class Test
{

	/** @var class-string-map<T of Foo, T> */
	public array $map = [];

	/** @var class-string-map<T of Foo, list<T>> */
	public array $lists = [];

	/** @var array<K of key-of<Config>|int, Config[K]> */
	public array $config = [];

	/** @var array{a: bool, ...<K of key-of<Config>|int, Config[K]>} */
	public array $shape = ['a' => true];

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case0(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// the value of a constant key is the item type for it
		$this->map[Bar::class] = new Bar();
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case1(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->map[Bar::class] = new Baz();
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case2(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// a key that may name any subclass of Foo takes only a value of every one of them
		$this->map[$class] = $foo;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case3(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// the template of the method names the class of its value
		$this->map[$tClass] = $t;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case4(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->map[$tClass] = $foo;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case5(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->lists[Bar::class][] = new Bar();
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case6(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->lists[Bar::class][] = new Baz();
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case7(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->config['host'] = 'x';
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case8(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->config['host'] = 1;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case9(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->config['port'] = 1;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case10(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->config[5] = 1.0;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case11(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->config[5] = 'x';
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case12(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->config[$i] = 1.0;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case13(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// a string may be 'port'
		$this->config[$s] = 'x';
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case14(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->shape['a'] = false;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case15(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->shape['host'] = 'x';
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case16(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->shape['host'] = 1;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case17(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->shape[5] = 1.0;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case18(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->shape[5] = 'x';
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case19(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->map = [];
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case20(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->map = [Bar::class => new Bar(), Baz::class => new Baz()];
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case21(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->map = [Bar::class => new Baz()];
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case22(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// a Foo at any class-string<Foo> may be a Bar at Baz::class
		$this->map = $plain;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case23(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// class-string<Bar> may name a subclass of Bar
		$this->map = $plainBar;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case24(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// the same entries whatever the template is named
		$this->map = $sameMap;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case25(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->map = $renamed;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case26(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// fewer keys, each with the value for it
		$this->map = $barMap;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case27(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->map = $looser;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case28(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->lists = $sameLists;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case29(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// a list of Foo at Bar::class is not a list of Bar
		$this->lists = $map;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case30(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		// what it is for the array of the bound
		$plain = $this->map;
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case31(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->config = ['host' => 'x', 'port' => 1, 3 => 1.0];
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case32(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->config = ['host' => 1];
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case33(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->shape = ['a' => true, 'host' => 'x', 7 => 2.0];
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case34(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->shape = ['a' => true, 'port' => 'x'];
	}

	/**
	 * @param class-string<Foo> $class
	 * @param class-string<T> $tClass
	 * @param T $t
	 * @param array<class-string<Foo>, Foo> $plain
	 * @param array<class-string<Bar>, Bar> $plainBar
	 * @param class-string-map<U of Bar, U> $barMap
	 * @param class-string-map<U of Foo, U> $sameMap
	 * @param class-string-map<V of Foo, V> $renamed
	 * @param class-string-map<U of Foo, Foo> $looser
	 * @param class-string-map<U of Foo, list<U>> $sameLists
	 * @param class-string-map<U of Foo, list<Foo>> $map
	 * @template T of Foo
	 */
	public function case35(string $class, Foo $foo, string $tClass, object $t, int $i, string $s, array $plain, array $plainBar, array $barMap, array $sameMap, array $renamed, array $looser, array $sameLists, array $map): void
	{
		$this->shape = ['a' => true, 'zzz' => 'x'];
	}

}

class UnsealedKeyTemplates
{

	/** @var array{a: bool, ...<K of string, list<K>>} */
	public array $shape = ['a' => true];

	/** @var array<K of string, list<K>> */
	public array $arr = [];

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $exact
	 * @param array{a: bool, ...<K of string, list<string>>} $loose
	 * @param array{a: list<'a'>, ...<K of string, list<K>>} $exactExtras
	 * @param array{a: list<'a'>, ...<K of string, list<string>>} $looseExtras
	 */
	public function doFoo(array $exact, array $loose, array $exactExtras, array $looseExtras): void
	{
		$this->shape = $exact;
		$this->shape = $loose;
		$this->arr = $exactExtras;
		$this->arr = $looseExtras;
	}

}
