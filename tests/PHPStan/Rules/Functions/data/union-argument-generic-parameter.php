<?php declare(strict_types = 1); // lint >= 8.0

namespace UnionArgumentGenericParameter;

interface AorB {}

final class A implements AorB {}

final class B implements AorB {}

/** @template T of AorB */
final class Box
{

	/** @var T */
	public $value;

	/** @param T $value */
	public function __construct(AorB $value)
	{
		$this->value = $value;
	}

	/** @param T $value */
	public function set(AorB $value): void
	{
		$this->value = $value;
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
}

/** @return list<Box<A>|Box<B>> */
function boxes(): array
{
	return [];
}

/**
 * @param Box<A>|Box<B> $boxes
 * @param Box<A>|Box<B> $otherBoxes
 */
function fromParameter(Box $boxes, Box $otherBoxes, A $a): void
{
	run($boxes);
	run(box: $boxes);
	put($boxes, $a);
	sameType($boxes, $boxes);
	sameType($boxes, $otherBoxes);

	foreach (boxes() as $box) {
		run($box);
	}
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
	put($box, new A());
}

/** @param Box<A>|int $box */
function notGeneric($box): void
{
	run($box);
}
