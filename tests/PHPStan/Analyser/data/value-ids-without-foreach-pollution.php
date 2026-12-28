<?php

namespace ValueIdsWithoutForeachPollution;

use function PHPStan\Testing\assertType;

/** @param int|string $a */
function copiedInTheLoop($a): void
{
	$b = null;
	foreach ([1, 2] as $_) {
		$b = $a;
	}
	assertType('true', $a === $b);
	if (is_int($b)) {
		assertType('int', $a);
	}
}

function definedInTheLoop(): void
{
	foreach ([1, 2] as $_) {
		$a = rand(0, 1) === 0 ? 1 : 'x';
		$b = $a;
	}
	assertType('bool', $a === $b);
	if (is_int($b)) {
		assertType("1|'x'", $a);
	}
}
