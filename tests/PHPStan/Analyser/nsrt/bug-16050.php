<?php declare(strict_types = 1);

namespace Bug16050;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

/** @param list<string> $x */
function emptyListForgotten(array $x): void
{
	if (count($x) > 0 && count($x) <= 12) {
		assertType('int<1, 12>', count($x));
		return;
	}

	assertType('0|int<13, max>', count($x));
	assertNativeType('0|int<13, max>', count($x));
	if (count($x) > 12) {
		assertType('int<13, max>', count($x));
		return;
	}

	assertType('0', count($x));
}
