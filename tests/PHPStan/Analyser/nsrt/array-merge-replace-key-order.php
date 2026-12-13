<?php declare(strict_types = 1);

namespace ArrayMergeReplaceKeyOrder;

use function PHPStan\Testing\assertType;

function shapesInDifferentOrders(bool $b): void
{
	$a = $b ? ['a' => 1, 'b' => 2, 'z' => 'z'] : ['b' => 'x', 'a' => 'y', 'w' => true];
	assertType("'a'|'b'|'w'|'z'", array_key_first(array_merge($a)));
	assertType("'a'|'b'|'w'|'z'", array_key_first(array_replace($a)));
}

function shapesInOneOrder(bool $b): void
{
	$a = $b ? ['a' => 1, 'b' => 2, 'z' => 'z'] : ['a' => 'y', 'b' => 'x', 'w' => true];
	assertType("'a'", array_key_first(array_merge($a)));
	assertType("'a'", array_key_first(array_replace($a)));
	assertType("'a'", array_key_first(array_replace($a, ['c' => 5])));
}

function keyMissingWhereFirstListed(bool $b): void
{
	$first = $b ? ['x' => 1, 'a' => 1] : ['x' => 1];
	// without 'a' in $first, 'a' comes after 'b'
	assertType("'a'|'b'|'x'", array_key_last(array_merge($first, ['b' => 2, 'a' => 2])));
	assertType("'a'|'b'|'x'", array_key_last(array_replace($first, ['b' => 2, 'a' => 2])));
	// without 'a' in $first, 'a' comes after the appended 7
	assertType("0|'a'|'x'", array_key_last(array_merge($first, [7, 'a' => 2])));
	// no other key comes before 'a', so it is where the result lists it
	assertType("'a'", array_key_last(array_replace($first, ['a' => 2])));
	assertType("'b'", array_key_last(array_replace($first, ['a' => 2, 'b' => 2])));
}

function appendedValueMissing(bool $b): void
{
	// without 'x', 'y' gets the key 0 and comes after 'k'
	$a = $b ? [10 => 'x', 'k' => 1, 20 => 'y'] : ['k' => 1, 20 => 'y'];
	assertType("0|1|'k'", array_key_first(array_merge($a)));
	$c = $b ? [0 => 'x', 'k' => 1] : ['k' => 1];
	assertType("0|1|'k'|'z'", array_key_first(array_merge($c, ['z' => 1, 5 => 'q'])));
	// no value is appended after 'z', so the order stays
	assertType("'z'", array_key_last(array_merge($c, ['z' => 1])));
	$list = $b ? ['x', 'y'] : ['x'];
	assertType('1|2', array_key_last(array_merge($list, ['q'])));
}

function lists(bool $b): void
{
	$list = $b ? [1, 2] : [3];
	assertType('0|1', array_key_last(array_merge(['k' => 1], $list)));
}
