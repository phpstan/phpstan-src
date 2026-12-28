<?php declare(strict_types = 1);

namespace VariableCopies;

use function PHPStan\Testing\assertNativeType;
use function PHPStan\Testing\assertType;

/** @param int|string|null $a */
function narrowsTheSource($a): void
{
	$b = $a;
	if (is_int($b)) {
		assertType('int', $a);
		assertType('int', $b);
	} else {
		assertType('string|null', $a);
	}
	assertType('int|string|null', $a);
}

/** @param \Exception|\Error $a */
function narrowsTheCopy($a): void
{
	$b = $a;
	if ($a instanceof \Error) {
		assertType('Error', $b);
	} else {
		assertType('Exception', $b);
	}
}

/** @param int|string|null $a */
function narrowsAfterEarlyExit($a): void
{
	$value = $a;
	if (!is_int($a)) {
		throw new \LogicException();
	}
	assertType('int', $value);
}

function comparison(int $a, int $max): void
{
	$b = $a;
	if ($a > 5) {
		assertType('int<6, max>', $b);
	}
	if ($b < 3) {
		assertType('int<min, 2>', $a);
	}
}

/** @param positive-int $a */
function nativeType(int $a): void
{
	$b = $a;
	if ($a !== 3) {
		assertType('int<1, 2>|int<4, max>', $b);
		assertNativeType('int<min, 2>|int<4, max>', $b);
	}
}

/** @param int|string $a */
function identical($a, float $f): void
{
	$b = $a;
	$c = $b;
	assertType('true', $a === $b);
	assertType('true', $a === $c);
	assertType('false', $c !== $a);
	$g = $f;
	assertType('bool', $f === $g); // NAN
}

/** @param int|string $a */
function copyOfCopyOutlivesTheMiddle($a): void
{
	$b = $a;
	$c = $b;
	$b = 'other';
	if (is_int($c)) {
		assertType('int', $a);
		assertType("'other'", $b);
	}
}

/**
 * @param int|string $a
 * @param int|string $other
 */
function reassigned($a, $other): void
{
	$b = $a;
	$a = $other;
	assertType('bool', $a === $b);
	if (is_int($a)) {
		assertType('int|string', $b);
		assertType('int', $other);
	}
}

/** @param int|string $a */
function incremented($a): void
{
	$b = $a;
	if (is_int($a)) {
		$a++;
		assertType('int', $b);
		assertType('bool', $a === $b);
	}
}

/** @param int|string $a */
function writtenThroughReference($a): void
{
	$r = &$a;
	$b = $a;
	$r = rand(0, 1) === 0 ? 1 : 'x';
	assertType('bool', $a === $b);
	if (is_int($b)) {
		assertType("1|'x'", $a);
	}
}

/** @param int|string $a */
function passedByReference($a): void
{
	$b = $a;
	settype($a, 'string');
	assertType('bool', $a === $b);
}

/** @param int|string $a */
function writtenByClosure($a): void
{
	$b = $a;
	$f = static function () use (&$a): void {
		$a = rand(0, 1) === 0 ? 1 : 'x';
	};
	$f();
	assertType('bool', $a === $b);
}

/** @param int|string $a */
function copiedAfterClosureWasCreated($a): void
{
	$f = static function () use (&$a): void {
		$a = rand(0, 1) === 0 ? 1 : 'x';
	};
	$b = $a;
	$f();
	assertType('bool', $a === $b);
}

/** @param int|string $a */
function writtenByVariableVariable($a, string $name): void
{
	$b = $a;
	$$name = 'x';
	assertType('bool', $a === $b);
}

/** @param array{x?: int} $a */
function arrayOffset(array $a): void
{
	$b = $a;
	if (isset($a['x'])) {
		assertType('array{x: int}', $b);
	}
}

/** @param array{x?: int} $a */
function arrayWriteEndsTheCopy(array $a): void
{
	$b = $a;
	$b['x'] = 5;
	assertType('array{x: 5}', $b);
	assertType('array{x?: int}', $a);
}

/** @param int|string $a */
function assignedInOneBranch($a, bool $c): void
{
	$b = 1;
	if ($c) {
		$b = $a;
	}
	assertType('bool', $a === $b);
	if (is_string($a)) {
		assertType('int|string', $b);
	}
}

/** @param int|string $a */
function assignedInBothBranches($a, bool $c): void
{
	if ($c) {
		$b = $a;
	} else {
		echo 'x';
		$b = $a;
	}
	assertType('true', $a === $b);
}

/**
 * @param int|string $x
 * @param int|string $y
 */
function sameValueOnEachSide($x, $y, bool $c, bool $d): void
{
	$x1 = $x;
	$y1 = $y;
	if ($c) {
		$a = $x;
		$b = $x;
	} else {
		$a = $y;
		$b = $y;
	}
	if ($d) {
		$e = $x;
	} else {
		$e = $y;
	}
	assertType('true', $a === $b);
	assertType('bool', $a === $e);
	assertType('bool', $a === $x);
	if (is_int($a)) {
		assertType('int', $b);
		assertType('int|string', $e);
		assertType('int|string', $x1);
		assertType('int|string', $y1);
	}
}

/**
 * @param int|string $a
 * @param list<int|string> $list
 */
function writtenLaterInLoop($a, array $list): void
{
	$b = $a;
	foreach ($list as $item) {
		assertType('bool', $a === $b);
		if (is_int($a)) {
			assertType('int|string', $b);
		}
		$a = $item;
	}
	assertType('bool', $a === $b);
}

/** @param list<int|string> $list */
function copiedInLoop(array $list): void
{
	$previous = null;
	foreach ($list as $item) {
		assertType('bool', $previous === $item);
		$copy = $item;
		if (is_int($copy)) {
			assertType('int', $item);
			echo 'x';
		}
		assertType('true', $copy === $item);
		$previous = $item;
	}
	assertType('int|string|null', $previous);
}

/**
 * @param int|string $a
 * @param list<int|string> $list
 */
function notWrittenInLoop($a, array $list): void
{
	$b = $a;
	$sum = 0;
	foreach ($list as $item) {
		if (is_int($a)) {
			assertType('int', $b);
			$sum += $a;
		}
	}
	assertType('true', $a === $b);
}

/**
 * @param int|string $a
 * @param int|string $other
 */
function writtenInFinally($a, $other): void
{
	$b = $a;
	try {
		echo 'x';
	} finally {
		$a = $other;
	}
	assertType('bool', $a === $b);
	assertType('true', $a === $other);
}

/**
 * @param int|string $a
 * @param int|string $other
 */
function writtenInFinallyAfterBreak($a, $other, bool $c): void
{
	$b = 1;
	while (true) {
		try {
			if ($c) {
				$b = $a;
				break;
			}
			$b = 2;
			break;
		} finally {
			$a = $other;
		}
	}
	assertType('bool', $a === $b);
}

/** @param int|string $a */
function capturedByValue($a): void
{
	$b = $a;
	$f = static fn (): int => is_int($a) ? $b : 0;
	$g = static function () use ($a, $b): void {
		if (is_int($a)) {
			assertType('int|string', $b);
		}
	};
}

/**
 * @param list<\DateTimeImmutable> $list
 * @param list<\DateTimeImmutable> $fallback
 */
function overwrittenCopyIsNotNullWhenTheSourceIsNot(?\DateTimeImmutable $a, array $list, array $fallback): void
{
	$b = $a;
	foreach ($list as $item) {
		$b = $b === null ? $item : $b->setTime(0, 0);
	}
	if ($b === null) {
		foreach ($fallback as $item) {
			$b = $b === null ? $item : $b->setTime(0, 0);
		}
	}
	if ($a !== null) {
		assertType('DateTimeImmutable', $b);
	}
}
