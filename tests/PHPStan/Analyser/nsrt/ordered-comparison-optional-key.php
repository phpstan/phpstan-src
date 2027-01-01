<?php declare(strict_types = 1);

namespace OrderedComparisonOptionalKey;

use function PHPStan\Testing\assertType;

function optionalKeyBeforeRequired(bool $b): void
{
	$a = [];
	if ($b) {
		$a['a'] = 1;
	}
	$a['b'] = 2;

	// without 'a', both arrays are ['b' => 2]
	assertType('bool', $a === ['b' => 2]);
	assertType('bool', $a == ['b' => 2]);
	assertType('bool', ['b' => 2] === $a);
	assertType('false', $a === ['b' => 3]);
	assertType('false', $a === ['c' => 2]);
}

function optionalKeyNotOnTheRight(bool $b): void
{
	$v = $b ? [0 => 2] : [1 => 1, 'c' => 1];
	$r = array_replace($v);
	assertType('bool', $r === [1 => 1, 'c' => 1]);
}

function looseComparisonIgnoresKeyOrder(): void
{
	$x = ['a' => 1, 'b' => 2];
	$y = ['b' => 2, 'a' => 1];
	assertType('true', $x == $y);
	assertType('false', $x === $y);
	assertType('true', $x === ['a' => 1, 'b' => 2]);
	assertType('false', $x == ['a' => 1, 'b' => 3]);
	assertType('false', $x == ['a' => 1]);
}

function looseComparisonWithOptionalKey(bool $b): void
{
	$a = ['b' => 2];
	if ($b) {
		$a['a'] = 1;
	}

	assertType('bool', $a == ['a' => 1, 'b' => 2]);
	assertType('bool', $a == ['b' => 2]);
	assertType('false', $a == ['c' => 2]);
}

function looseComparisonWithUnknownValue(int $i): void
{
	$x = ['a' => $i, 'b' => 2];

	// equal only when $i is 1
	assertType('bool', $x == ['a' => 1, 'b' => 2]);
	assertType('bool', $x == ['b' => 2, 'a' => 1]);
	assertType('false', $x == ['a' => 1, 'b' => 3]);
}
