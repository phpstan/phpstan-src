<?php

namespace FunctionTypeAliasesRule;

/** @phpstan-type ClassAlias int */
class Src
{
}

/**
 * @template T
 */
class Foo
{

	/**
	 * @template U
	 * @phpstan-type T int
	 * @phpstan-type U string
	 * @phpstan-type Gen<T> list<T>
	 * @phpstan-type Missing array
	 * @phpstan-type Circ Circ
	 * @phpstan-type Src int
	 * @phpstan-type Bad Unknown
	 * @phpstan-type GlobalTypeAlias int
	 * @phpstan-import-type Nope from Src
	 * @phpstan-import-type ClassAlias from Nowhere
	 * @phpstan-import-type ClassAlias from Src as Over
	 * @phpstan-type Over int
	 * @param U $u
	 */
	public function doFoo($u): void
	{
	}

	/**
	 * @phpstan-type Pair<A, B> array{A, B}
	 * @phpstan-type TooFewArguments Pair<int>
	 * @phpstan-type Bounded<B of int> list<B>
	 * @phpstan-type OutsideBound Bounded<'x'>
	 */
	public function doBaz(): void
	{
	}

	/**
	 * @phpstan-type Fine array{int}
	 * @phpstan-import-type ClassAlias from Src
	 */
	public function doBar(): void
	{
	}

}

/**
 * @template V
 * @phpstan-import-type ClassAlias from Src as V
 * @param V $v
 */
function shadowedByImport($v): void
{
}
