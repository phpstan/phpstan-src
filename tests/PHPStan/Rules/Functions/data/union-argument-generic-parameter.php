<?php declare(strict_types = 1);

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
	$box->value = $value;
}

/**
 * @template T of AorB
 * @param Box<T> $first
 * @param Box<T> $second
 */
function sameType(Box $first, Box $second): void
{
}

/** @param Box<A>|Box<B> $box */
function takeUnion(Box $box): void
{
}

/** @param Box<A|B> $box */
function takeWide(Box $box): void
{
}

/** @return list<Box<A>|Box<B>> */
function boxes(): array
{
	return [];
}

/** @param Box<A>|Box<B> $boxes */
function fromParameter(Box $boxes, A $a): void
{
	run($boxes);
	takeUnion(same($boxes));
	takeWide(same($boxes));
	put($boxes, $a);
	sameType($boxes, $boxes);

	foreach (boxes() as $box) {
		run($box);
	}
}
