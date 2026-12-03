<?php declare(strict_types = 1);

namespace ArrayShapeKeyOrder;

use function PHPStan\Testing\assertType;

/**
 * @param array{a: int, b: int} $p
 * @param array{b: int, a: int} $q
 */
function phpDocShapes(array $p, array $q): void
{
	// a PHPDoc shape does not say in which order its keys come
	assertType('bool', $p === $q);

	$x = ['b' => 2, 'a' => 1];
	assertType('bool', $p === $x);
}

/**
 * @param array{a: int, b: int} $p
 * @param array{a: int, c: int} $q
 * @param array{a: int, b?: int} $r
 */
function phpDocShapesWithDifferentKeys(array $p, array $q, array $r): void
{
	assertType('false', $p === $q);
	assertType('false', $q === $p);
	assertType('bool', $p === $r);
	assertType('false', $p == $q);
}

/**
 * @param array{a: int, b: 1} $s
 * @param array{a: int, b: 2} $t
 */
function phpDocShapesWithDifferentValues(array $s, array $t): void
{
	assertType('false', $s == $t);
}

function literalArrays(): void
{
	$x = ['a' => 1, 'b' => 2];
	$y = ['b' => 2, 'a' => 1];
	assertType('false', $x === $y);
	assertType('true', $x === ['a' => 1, 'b' => 2]);
}

/**
 * @param list<array{start: float, end: float}> $segments
 * @param array<string, mixed> $call
 */
function literalShapeHoldsPhpDocShape(array &$segments, array $call): void
{
	$start = $call['start'];
	$end = $start + $call['time'];
	$segments[] = ['start' => $start, 'end' => $end];

	// the literal shape holds the PHPDoc one once it forgets its key order
	assertType('non-empty-list<array{start: mixed, end: (array|float|int)}>', $segments);
}

