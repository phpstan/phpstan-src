<?php

namespace Bug16011Nsrt;

use function PHPStan\Testing\assertType;

function f(string $name): void
{
	if (preg_match('/^p([a-z]+)?(x)?$/', $name, $m)) {
		if (!isset($m[1])) {
			$m[1] = false;
			assertType("array{0: non-falsy-string, 2?: 'x', 1: false}", $m);
		}
		assertType("array{0: non-falsy-string, 2?: 'x', 1: string|false}", $m);
	}
}

/** @param list{0: string, 1?: int, 2?: int} $a */
function g(array $a): void
{
	if (!isset($a[1])) {
		$a[1] = true;
		assertType('array{0: string, 2?: int, 1: true}', $a);
	}
}

/** @param list{0: string, 1: string, 2?: string} $a */
function keepsListAfterStaleNextIndex(array $a): void
{
	if (!array_key_exists(2, $a)) {
		$a[2] = 'x';
		assertType('true', array_is_list($a));
	}
}
