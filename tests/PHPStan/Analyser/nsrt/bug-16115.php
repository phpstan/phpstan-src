<?php // lint >= 8.0

namespace Bug16115;

use function PHPStan\Testing\assertType;

function zero(bool $flag, int|float $d): int|float
{
	$r = $flag ? 0.0 : $d;
	if ($flag) {
		assertType('true', $flag);
		assertType('float|int', $d);
		assertType('0.0', $r);
	}
	assertType('bool', $flag);

	return $flag ? 1 : $r;
}

function reversed(bool $flag, ?float $d): void
{
	$r = $flag ? $d : -0.0;
	if (!$flag) {
		assertType('false', $flag);
		assertType('float|null', $d);
	}
	assertType('bool', $flag);
}

function strings(bool $flag, float|string $d): void
{
	$r = $flag ? 0.0 : $d;
	if ($flag) {
		assertType('true', $flag);
		assertType('float|string', $d);
	}
}

function disjoint(bool $flag, int $d): void
{
	$r = $flag ? 0.0 : $d;
	if ($r) {
		assertType('false', $flag);
	}
	if ($r === 0.0) {
		assertType('true', $flag);
	}
}

function nullable(?float $d): void
{
	$r = $d;
	if ($r !== null) {
		assertType('float', $d);
	}
}

function nonZeroInteger(bool $flag, int|float $d): void
{
	$r = $flag ? 0.0 : $d;
	if (is_int($r) && $r !== 0) {
		assertType('false', $flag);
	}
}

function truthyResult(bool $flag, int|float $d): void
{
	$r = $flag ? 0.0 : $d;
	if ($r) {
		assertType('false', $flag);
	}
}

function explicitZeros(bool $flag, int|float $d): void
{
	$r = $flag ? 0.0 : $d;
	if ($r !== 0.0 && $r !== 0) {
		assertType('false', $flag);
	}
	if ($r !== 0 && $r !== 0.0) {
		assertType('false', $flag);
	}
	if ($r !== 0) {
		assertType('bool', $flag);
	}
	if ($r === 0.0) {
		assertType('bool', $flag);
	}
}
