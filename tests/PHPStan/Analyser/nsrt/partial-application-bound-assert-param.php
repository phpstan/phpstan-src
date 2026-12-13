<?php // lint >= 8.6
namespace CoverageGapB2PartialApplicationBoundAssertParam;
use function PHPStan\Testing\assertType;

/** @phpstan-assert int $x */
function assertInt(mixed $x, int $other): bool { return true; }

function f(mixed $x): void {
	$c = assertInt($x, ?);
	assertType('static-Closure(int): bool', $c);
	assertType('mixed', $x);
}
