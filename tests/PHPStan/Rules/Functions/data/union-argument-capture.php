<?php declare(strict_types = 1); // lint >= 8.0

namespace UnionArgumentCapture;

interface AorB {}

final class A implements AorB {}

final class B implements AorB {}

/** @template T of AorB */
final class Box
{

	/** @param T $value */
	public function __construct(private AorB $value)
	{
	}

	/** @param T $value */
	public function set(AorB $value): void
	{
		$this->value = $value;
	}

	/** @return T */
	public function get(): AorB
	{
		return $this->value;
	}

}

/**
 * @template T of AorB
 * @param Box<T> $box
 */
function run(Box $box): void
{
}

/**
 * @template T of AorB
 * @param Box<T> $box
 * @return Box<T>
 */
function same(Box $box): Box
{
	return $box;
}

/**
 * @template T of AorB
 * @param Box<T> $box
 * @param T $value
 */
function put(Box $box, AorB $value): void
{
	$box->set($value);
}

/**
 * @template T of AorB
 * @param Box<T> $first
 * @param Box<T> $second
 */
function sameType(Box $first, Box $second): void
{
	$first->set($second->get());
}

/**
 * @template T of AorB
 * @template U of AorB
 * @param Box<T> $first
 * @param Box<U> $second
 */
function pair(Box $first, Box $second): void
{
}

/** @param Box<A|B> $box */
function takeWide(Box $box): void
{
	$box->set(new B());
}

final class Boxes
{

	/**
	 * @template T of AorB
	 * @param Box<T> $box
	 * @return Box<T>
	 */
	public function same(Box $box): Box
	{
		return $box;
	}

}

/**
 * @param Box<A>|Box<B> $boxes
 * @param Box<A>|Box<B> $otherBoxes
 * @param Box<A>|int $boxOrInt
 */
function doFoo(Box $boxes, Box $otherBoxes, Box|int $boxOrInt, A $a, Boxes $factory): void
{
	run($boxes);
	run(box: $boxes);
	pair($boxes, $otherBoxes);
	put($boxes, $a);
	sameType($boxes, $boxes);
	sameType($boxes, $otherBoxes);
	takeWide($boxes);
	takeWide(same($boxes));
	same($boxes)->set($a);
	$factory->same($boxes)->set($a);
	run($boxOrInt);
}

/**
 * @param Box<A> $boxA
 * @param Box<B> $boxB
 */
function correlated(bool $flag, Box $boxA, Box $boxB): void
{
	if ($flag) {
		$box = $boxA;
		$value = new A();
	} else {
		$box = $boxB;
		$value = new B();
	}

	put($box, $value);
}
