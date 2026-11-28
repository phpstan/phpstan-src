<?php declare(strict_types = 1);

namespace TemplateTypeWithinBound;

interface Animal {}
final class Dog implements Animal {}
final class Cat implements Animal {}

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
 * @template T
 * @template U of T
 * @param T $t
 * @param U $u
 */
function pair($t, $u): void
{
}

/**
 * @template TValue
 * @template TList of list<TValue>
 * @param TValue $value
 * @param TList $list
 */
function firstOf($value, $list): void
{
}

function calls(Num $n, Imposter $i, Dog $d, Cat $c): void
{
	max($n, $n);
	max($i, $i);
	max($n, $i);
	pair(1, 'a');
	pair($d, $c);
	pair($d, $d);
	firstOf('a', ['a', 'b']);
	firstOf(1, ['a']);
	firstOf('a', [1, 2]);
}
