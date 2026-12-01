<?php // lint >= 8.0

namespace SubtractMixed;

use function PHPStan\Testing\assertType;

/**
 * @param int|0.0|''|'0'|array{}|false|null $moreThenFalsy
 */
function subtract(mixed $m, $moreThenFalsy) {
	if ($m !== true) {
		assertType("mixed~true", $m);
		assertType('bool', (bool) $m); // mixed could still contain something truthy
	}
	if ($m !== false) {
		assertType("mixed~false+true", $m);
		assertType('bool', (bool) $m); // mixed could still contain something falsy
	}
	if (!is_bool($m)) {
		assertType('mixed~bool', $m);
		assertType('bool', (bool) $m);
	}
	if (!is_array($m)) {
		assertType('mixed~array<mixed, mixed>+bool', $m);
		assertType('bool', (bool) $m);
	}

	if ($m) {
		assertType("mixed~(0|0.0|''|'0'|array{}|false|null)+(non-empty-array<mixed, mixed>|true)", $m);
		assertType('true', (bool) $m);
	}
	if (!$m) {
		assertType("0|0.0|''|'0'|array{}|false|null", $m);
		assertType('false', (bool) $m);
	}
	if (!$m) {
		if (!is_int($m)) {
			assertType("0.0|''|'0'|array{}|false|null", $m);
			assertType('false', (bool)$m);
		}
		if (!is_bool($m)) {
			assertType("0|0.0|''|'0'|array{}|null", $m);
			assertType('false', (bool)$m);
		}
	}

	if (!$m || is_int($m)) {
		assertType("0.0|''|'0'|array{}|int|false|null", $m);
		assertType('bool', (bool) $m);
	}

	if ($m !== $moreThenFalsy) {
		assertType('mixed+(0.0|\'\'|\'0\'|array<mixed>|bool|int|null)', $m);
		assertType('bool', (bool) $m); // could be true
	}

	if ($m != 0 && !is_array($m) && $m != null && !is_object($m)) { // subtract more types then falsy
		assertType("mixed~(0|0.0|''|'0'|array<mixed, mixed>|object|false|null)+(int<min, -1>|int<1, max>|true)", $m);
		assertType('true', (bool) $m);
	}
}
