<?php declare(strict_types = 1);

namespace UnionReceiverGenericParameter;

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
 * @param Box<A>|Box<B> $boxes
 * @param Box<AorB>|Box<A> $atLeastA
 */
function unionReceiver(Box $boxes, Box $atLeastA): void
{
	$boxes->set(new A());
	$boxes->set(new B());

	$atLeastA->set(new A());
	$atLeastA->set(new B());
}

/**
 * @param array<Box<A>>|array<Box<B>> $boxes
 */
function unionOfArrays(array $boxes): void
{
	foreach ($boxes as $box) {
		$box->set(new B());
	}
}

function narrowedByInstanceof(object $o): void
{
	if ($o instanceof Box) {
		$o->set(new B());
	}
}
