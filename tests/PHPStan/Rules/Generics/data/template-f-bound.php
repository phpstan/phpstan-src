<?php declare(strict_types = 1);

namespace TemplateFBoundRules;

/** @template T */
interface Comparable
{

	/** @param T $other */
	public function compareTo($other): int;

}

/** @implements Comparable<Num> */
final class Num implements Comparable
{

	public function compareTo($other): int
	{
		return 0;
	}

}

/** @implements Comparable<Num> */
final class Imposter implements Comparable
{

	public function compareTo($other): int
	{
		return 0;
	}

}

/**
 * @template T of Comparable<T>
 * @param T $a
 * @param T $b
 * @return T
 */
function max($a, $b)
{
	return $a->compareTo($b) > 0 ? $a : $b;
}

/**
 * @template A of list<B>
 * @template B of array<string, A>
 * @param A $a
 * @param B $b
 */
function guardedCycle($a, $b): void
{
}

/**
 * @template T of Comparable<T>
 */
final class Sorted
{

}

/**
 * @param Sorted<Num> $nums
 * @param Sorted<Imposter> $imposters
 */
function sorted(Sorted $nums, Sorted $imposters): void
{
}

/**
 * @template T of Builder<T>
 */
abstract class Builder
{

}

/** @extends Builder<QueryBuilder> */
final class QueryBuilder extends Builder
{

}

/** @extends Builder<QueryBuilder> */
final class BorrowingBuilder extends Builder
{

}

/** @extends Builder<Num> */
final class NotABuilder extends Builder
{

}

/**
 * @template T of Updatable<T>
 */
interface Updatable
{

	/**
	 * @param T $object
	 */
	public function update(Updatable $object): void;

}
