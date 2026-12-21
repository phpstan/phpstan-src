<?php declare(strict_types = 1);

namespace Bug16030;

use function PHPStan\Testing\assertType;

/**
 * @param array{a1?: int, b1?: int, a2?: int, b2?: int, a3?: int, b3?: int, a4?: int, b4?: int} $a
 */
function f(array $a): void
{
	if (isset($a['a1']) || isset($a['b1'])) {
		echo 'x';
	}
	if (isset($a['a2']) || isset($a['b2'])) {
		echo 'x';
	}
	if (isset($a['a3']) || isset($a['b3'])) {
		echo 'x';
	}
	assertType('array{a1?: int, b1?: int, a2?: int, b2?: int, a3?: int, b3?: int, a4?: int, b4?: int}', $a);
	if (isset($a['a4']) || isset($a['b4'])) {
		echo 'x';
	}
	assertType('array{a1?: int, b1?: int, a2?: int, b2?: int, a3?: int, b3?: int, a4: int, b4?: int}|array{a1?: int, b1?: int, a2?: int, b2?: int, a3?: int, b3?: int, a4?: int, b4: int}|array{a1?: int, b1?: int, a2?: int, b2?: int, a3?: int, b3?: int}', $a);
}
