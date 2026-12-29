<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16110;

use function PHPStan\Testing\assertType;

/** @param 'ff'|'80' $hex */
function scale(string $hex): float
{
	assertType('int', intval($hex, 16));
	return 100 / intval($hex, 16);
}

function test(int $base): void
{
	assertType('int', intval('0755', 8));
	assertType('int', intval('ff', 16));
	assertType('int', intval('0x1A', 0));
	assertType('int', intval(base: 16, value: 'ff'));
	assertType('int', intval('1e3', $base));
	assertType('1000', intval('1e3', 10));
	assertType('1000', intval('1e3'));
	assertType('42', intval(42, $base));
	assertType('1', intval(true, 16));
}

/** @param '10'|42 $value */
function testMaybeString(string|int $value): void
{
	assertType('int', intval($value, 16));
	assertType('10|42', intval($value, 10));
	assertType('10|42', intval($value));
}
