<?php

namespace TraitTypeAliasTemplate;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type Foo array{2}
 */
trait WithAlias
{

	/**
	 * @param Foo $plain
	 * @param callable<T>(T): Foo $generic
	 * @param array<K of int, Foo> $keyed
	 */
	public function doFoo($plain, $generic, $keyed): void
	{
		assertType('array{2}', $plain);
		assertType('callable<T of mixed>(T): array{2}', $generic);
		assertType('array<K of int, array{2}>', $keyed);
	}

	/**
	 * @template T of Foo
	 * @param T $p
	 * @return T
	 */
	public function doBar($p)
	{
		assertType('T of array{2} (method TraitTypeAliasTemplate\UsesWithAlias::doBar(), argument)', $p);
		return $p;
	}

	/**
	 * @template V
	 * @param callable<U of Foo, V>(U, V): void $shadowing
	 * @param V $v
	 */
	public function doBaz($shadowing, $v): void
	{
		assertType('callable<U of array{2}, V of mixed>(U, V): void', $shadowing);
	}

}

/**
 * @phpstan-type Foo array{1}
 */
final class UsesWithAlias
{

	use WithAlias;

}
