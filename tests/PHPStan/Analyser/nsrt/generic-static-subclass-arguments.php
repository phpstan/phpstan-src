<?php declare(strict_types = 1);

namespace GenericStaticSubclassArguments;

use function PHPStan\Testing\assertType;

/** @template-covariant T */
interface Coll
{

	/** @return static<T> */
	public function filter();

	/**
	 * @template U
	 * @param callable(T): U $f
	 * @return static<U>
	 */
	public function map(callable $f);

}

/** @implements Coll<int> */
final class IntVec implements Coll
{

	public function filter()
	{
		return $this;
	}

	public function map(callable $f)
	{
		throw new \Exception();
	}

}

/**
 * @template-covariant T
 * @implements Coll<T>
 */
final class Vec implements Coll
{

	public function filter()
	{
		return $this;
	}

	public function map(callable $f)
	{
		throw new \Exception();
	}

}

/**
 * @template K
 * @template-covariant V
 * @implements Coll<V>
 */
final class Dict implements Coll
{

	public function filter()
	{
		return $this;
	}

	public function map(callable $f)
	{
		throw new \Exception();
	}

}

/**
 * @template K
 * @template V
 */
class Pair
{

	/** @return static<K, V> */
	public function same()
	{
		return $this;
	}

	/** @return static<V, K> */
	public function flip()
	{
		throw new \Exception();
	}

}

/** @extends Pair<int, string> */
final class IntStringPair extends Pair
{

}

/**
 * @param Vec<int> $vec
 * @param Dict<string, int> $dict
 */
function test(IntVec $intVec, Vec $vec, Dict $dict, IntStringPair $pair): void
{
	// an IntVec holds only ints, the strings are in some Coll
	assertType('GenericStaticSubclassArguments\Coll<\'a\'>', $intVec->map(static fn (int $i): string => 'a'));
	// an IntVec holds any int, not only 1
	assertType('GenericStaticSubclassArguments\Coll<1>', $intVec->map(static fn (int $i): int => 1));
	assertType('GenericStaticSubclassArguments\IntVec', $intVec->filter());
	assertType('GenericStaticSubclassArguments\Vec<\'a\'>', $vec->map(static fn (int $i): string => 'a'));
	assertType('GenericStaticSubclassArguments\Vec<int>', $vec->filter());
	assertType('GenericStaticSubclassArguments\Dict<mixed, \'a\'>', $dict->map(static fn (int $i): string => 'a'));
	assertType('GenericStaticSubclassArguments\IntStringPair', $pair->same());
	assertType('GenericStaticSubclassArguments\Pair<string, int>', $pair->flip());
}
