<?php declare(strict_types=1);

namespace Bug16098;

use function PHPStan\Testing\assertType;

/** @param array<int, string> $a */
function f(array $a): void
{
	foreach ([1, 3] as $i) {
		$s = array_values($a)[$i] ?? null;
		assertType('string|null', $s);
	}
}

/**
 * @param array<int, string> $a
 * @param 1|3 $i
 */
function withoutLoop(array $a, int $i): void
{
	$s = array_values($a)[$i] ?? null;
	$t = array_values($a)[$i] ?? null;
	assertType('string|null', $s);
	assertType('string|null', $t);
}
