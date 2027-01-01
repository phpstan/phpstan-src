<?php

namespace Bug16125;

use function PHPStan\Testing\assertType;

/**
 * @property-write positive-int $number
 * @property-read positive-int $readNumber
 */
final class NativeProperties
{
	public int $number = 1;

	public int $readNumber = 2;
}

function test(NativeProperties $value): void
{
	assertType('int', $value->number);
	assertType('int<1, max>', $value->readNumber);
}

/**
 * @template T
 * @property-write T $value
 */
final class GenericNative
{
	/** @var T */
	public mixed $value;
}

/** @param GenericNative<string> $box */
function generic(GenericNative $box): void
{
	assertType('string', $box->value);
}

class NativeBase
{
	public int $number;
}

/** @property-write positive-int $number */
final class NativeChild extends NativeBase
{
}

function inherited(NativeChild $child): void
{
	assertType('int', $child->number);
}
