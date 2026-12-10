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

/**
 * @param Box<A> $a
 * @param Box<B> $b
 */
function correlated(bool $flag, Box $a, Box $b): void
{
	if ($flag) {
		$box = $a;
		$value = new A();
	} else {
		$box = $b;
		$value = new B();
	}

	$box->value = $box->value;
	$box->value = $value;
	$box->value = new A();
}

/**
 * @param Box<A> $a
 * @param Box<B> $b
 */
function mismatched(bool $flag, Box $a, Box $b): void
{
	if ($flag) {
		$box = $a;
		$value = new B();
	} else {
		$box = $b;
		$value = new A();
	}

	$box->value = $value;
}

class WithValue
{
	/** @var int */
	public $value = 0;
}

class WithoutValue
{
}

/**
 * @param WithValue|WithoutValue $holder
 */
function propertyMissingOnOneMember($holder): void
{
	// reported as an undefined property, not checked against WithValue alone
	$holder->value = 'string';
}
