<?php declare(strict_types = 1);

namespace Bug16050;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

/** @param list<string> $x */
function emptyListForgotten(array $x): string
{
	if (count($x) > 0 && count($x) <= 12) {
		assertType('int<1, 12>', count($x));
		return 'some';
	} elseif (count($x) > 12) {
		assertType('int<13, max>', count($x));
		return 'many';
	}

	assertType('0', count($x));

	return 'none';
}

/** @param list<string> $x */
function afterCondition(array $x): void
{
	if (count($x) > 0 && count($x) <= 12) {
		return;
	}

	assertType('0|int<13, max>', count($x));
	assertNativeType('0|int<13, max>', count($x));
}

echo emptyListForgotten([]); // prints "none"
