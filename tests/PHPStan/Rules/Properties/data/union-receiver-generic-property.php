<?php declare(strict_types = 1);

namespace UnionReceiverGenericProperty;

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
 * @param Box<A>|Box<B> $boxes
 * @param Box<AorB>|Box<A> $atLeastA
 */
function unionReceiver(Box $boxes, Box $atLeastA): void
{
	$boxes->value = new A();
	$boxes->value = new B();

	$atLeastA->value = new A();
	$atLeastA->value = new B();
}

function narrowedByInstanceof(object $o): void
{
	if ($o instanceof Box) {
		$o->value = new B();
	}
}
