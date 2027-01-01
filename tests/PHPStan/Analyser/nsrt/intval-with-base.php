<?php

namespace IntvalWithBaseNsrt;

use function PHPStan\Testing\assertType;

assertType('493', intval('0755', 8));
assertType('255', intval('ff', 16));
assertType('26', intval('0x1A', 0));
assertType('755', intval('0755'));
assertType('755', intval('0755', 10));

// a base that is not a constant integer cannot be resolved
assertType('int', intval('ff', (int) $_GET['base']));

// a non-constant string cannot be resolved
assertType('int', intval((string) $_GET['hex'], 16));

/**
 * @param 'ff'|'80' $hex
 */
function scale(string $hex): float
{
	return 100 / intval($hex, 16);
}

assertType('float', scale('ff'));

/**
 * A non-string type in the union keeps the decimal path, because PHP ignores the
 * base for non-string arguments.
 *
 * @param 'ff'|int $value
 */
function stringOrInt($value): void
{
	assertType('int', intval($value, 16));
}

/**
 * @param 'ff'|bool $value
 */
function stringOrBool($value): void
{
	assertType('0|1', intval($value, 16));
}

/**
 * @param 0|1 $base
 */
function withBaseUnion(string $hex, int $base): int
{
	return intval($hex, $base);
}

assertType('int', withBaseUnion('ff', 16));
