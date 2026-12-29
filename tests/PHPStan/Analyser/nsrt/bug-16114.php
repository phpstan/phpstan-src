<?php

namespace Bug16114;

use function PHPStan\Testing\assertType;

/** @param list<int> $values */
function replace(array $values): void
{
	$rows = [];
	foreach ($values as $value) {
		$rows[] = ['a' => $value, 'b' => $value];
	}

	$top = $rows;
	if (isset($top[1])) {
		$top[1] = ['b' => 0, 'a' => 0];
		assertType('non-empty-list<array{a: int, b: int}>&hasOffsetValue(1, array{b: 0, a: 0})', $top);
		assertType('false', $top[1] === ['a' => 0, 'b' => 0]);
		sort($top);
	}

	$top = $rows;
	if (isset($top[1])) {
		$top[1] = ['a' => 0, 'b' => 0];
		assertType('non-empty-list<array{a: int, b: int}>&hasOffsetValue(1, array{a: 0, b: 0})', $top);
		assertType('false', $top[1] === ['b' => 0, 'a' => 0]);
	}

	$top = $rows;
	if (isset($top[1])) {
		$top[0] = ['b' => 0, 'a' => 0];
		assertType('non-empty-list<array{a: int, b: int}>&hasOffsetValue(0, array{b: 0, a: 0})&hasOffsetValue(1, array{a: int, b: int})', $top);
		usort($top, static fn (array $x, array $y): int => $x['a'] <=> $y['a']);
	}
}
