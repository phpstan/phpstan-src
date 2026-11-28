<?php // lint >= 8.0
declare(strict_types = 1);
namespace TemplateInvariantPin;

interface Animal {}
final class Dog implements Animal {}

/** @template T */
final class Inv
{

	/** @param T $value */
	public function __construct(public $value)
	{
	}

}

/** @template-covariant T */
final class Cov
{

	/** @param T $value */
	public function __construct(public $value)
	{
	}

}

/**
 * @template T
 * @param Inv<T> $box
 * @param T $value
 * @return T
 */
function put(Inv $box, $value)
{
	return $value;
}

/**
 * @template T
 * @param T $value
 * @param Inv<T> $box
 * @return T
 */
function putReversed($value, Inv $box)
{
	return $value;
}

/**
 * @template T
 * @param Inv<T> $a
 * @param Inv<T> $b
 * @return T
 */
function both(Inv $a, Inv $b)
{
	return $a->value;
}

/**
 * @template T
 * @param Cov<T> $box
 * @param T $value
 * @return T
 */
function putCovariant(Cov $box, $value)
{
	return $value;
}

/**
 * @param Inv<int> $int
 * @param Inv<string> $string
 * @param Inv<Animal> $animal
 * @param Cov<int> $covariantInt
 */
function calls(Inv $int, Inv $string, Inv $animal, Cov $covariantInt, Dog $dog): void
{
	put($int, 'a');
	putReversed('a', $int);
	put($int, 5);
	put($animal, $dog);
	both($int, $int);
	both($int, $string);
	putCovariant($covariantInt, 'a');
}
