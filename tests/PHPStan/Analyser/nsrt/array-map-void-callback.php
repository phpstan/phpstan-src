<?php

namespace ArrayMapVoidCallback;

use function PHPStan\Testing\assertType;

function log(int $i): void
{
	echo $i;
}

/**
 * @param list<int> $nums
 * @param callable(int): void $callback
 */
function doFoo(array $nums, callable $callback): void
{
	assertType('list<null>', array_map(static function (int $i): void {
		echo $i;
	}, $nums));
	assertType('list<null>', array_map('ArrayMapVoidCallback\\log', $nums));
	assertType('list<null>', array_map($callback, $nums));
	assertType('array{a: null, b: null}', array_map(static function (int $i): void {
		echo $i;
	}, ['a' => 1, 'b' => 2]));
	assertType('array{null, null}', array_map($callback, [1, 2]));
	assertType('list<null>', array_map(static function (int $i, int $j): void {
		echo $i + $j;
	}, $nums, $nums));
}
