<?php
namespace CoverageGapB2ClosureScalarQueries;
use function PHPStan\Testing\assertType;

/**
 * @template T
 * @param T $v
 * @return T
 */
function id($v) { return $v; }

function f(): void {
	$f = function (int $x): int { return $x; };
	assertType("'object'", gettype($f));
	assertType("'Closure'", get_debug_type($f));
	assertType('Closure(int): int', id($f));
	assertType('false', filter_var($f));
	assertType('*ERROR*', -$f);
}
