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

/**
 * @param array{a: int, b: string} $p
 */
function firstAndLast(array $p): void
{
	// the first and last key of a PHPDoc shape can be any of its keys
	assertType("'a'|'b'", array_key_first($p));
	assertType("'a'|'b'", array_key_last($p));
	assertType('int|string', reset($p));
	assertType('int|string', end($p));
	assertType('int|string', array_first($p));
	assertType('int|string', array_last($p));
	assertType('int|string', array_pop($p));

	$x = ['a' => 1, 'b' => 'x'];
	assertType("'a'", array_key_first($x));
	assertType("'b'", array_key_last($x));
	assertType('1', reset($x));
	assertType("'x'", end($x));
	assertType('1', array_first($x));
	assertType("'x'", array_last($x));
	assertType('1', array_shift($x));

	$y = rand(0, 1) ? ['a' => 1, 'b' => 'x'] : ['c' => true];
	assertType("'a'|'c'", array_key_first($y));
	assertType("'b'|'c'", array_key_last($y));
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

/**
 * @param array{a: array{id: 1}, b: array{id: 2}} $rows
 * @param array{a: int, b: string} $ab
 */
function functionsBuildingArraysFromShapeWithKeysInAnyOrder(array $rows, array $ab): void
{
	// the new array has its keys in the order of a shape that does not know it
	assertType("'a'|'b'", array_key_first(array_filter($ab, static fn ($v): bool => true)));
	assertType("'a'|'b'|'c'", array_key_first(array_replace($ab, ['c' => 1])));

	// the same functions over literal arrays know the order
	assertType("'a'", array_key_first(array_filter(['a' => 1, 'b' => 'x'], static fn ($v): bool => true)));
	assertType("'a'", array_key_first(array_replace(['a' => 1, 'b' => 2], ['c' => 1])));
	assertType("'rows'", array_key_first(compact('rows', 'ab')));
}

/**
 * @param list<bool> $flags
 */
function loopWideningKeyOrder(array $flags, string $s): void
{
	// the same keys in the same order in every pass keep it
	$data = [];
	foreach ($flags as $i => $flag) {
		$data[] = ['int', 'string|null', $s . $i];
	}
	foreach ($data as $row) {
		assertType('true', array_is_list($row));
		assertType('0', array_key_first($row));
	}

	// a pass can add the keys in another order than the previous one did
	$x = ['bundle' => 'b'];
	foreach ($flags as $flag) {
		if ($flag) {
			$x['css'] = 1;
		} else {
			$x['js'] = 2;
		}
	}
	assertType("'bundle'|'css'|'js'", array_key_last($x));
}
