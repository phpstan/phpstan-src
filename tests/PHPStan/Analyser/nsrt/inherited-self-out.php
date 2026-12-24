<?php

namespace InheritedSelfOut;

use function PHPStan\Testing\assertType;

/**
 * @template TKey
 * @template TValue
 */
class Pair
{

	/**
	 * @template TNew
	 * @param TNew $value
	 * @phpstan-self-out static<TKey, TNew>
	 */
	public function setValue($value): void
	{
	}

	/**
	 * @phpstan-self-out ($flag is true ? static<int, TValue> : static<string, TValue>)
	 */
	public function setKey(bool $flag): void
	{
	}

}

/**
 * @template TValue
 * @template TKey
 * @extends Pair<TValue, TKey>
 */
class FlippedPair extends Pair
{

	public function setValue($value): void
	{
	}

	public function setKey(bool $enabled): void
	{
	}

}

/** @param FlippedPair<string, int> $pair */
function test(FlippedPair $pair): void
{
	$pair->setValue(true);
	assertType('InheritedSelfOut\FlippedPair<string, true>', $pair);

	$pair->setKey(true);
	assertType('InheritedSelfOut\FlippedPair<int, true>', $pair);
}
