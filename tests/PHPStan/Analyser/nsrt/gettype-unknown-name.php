<?php // lint >= 8.0
namespace CoverageGapGettypeUnknownName;

use function PHPStan\Testing\assertType;

function f(int|string $x): void
{
	if (gettype($x) === 'unknown type') {
		assertType('int|string', $x); // could be never
	} else {
		assertType('int|string', $x);
	}

	if (gettype($x) !== 'unknown type') {
		assertType('int|string', $x);
	} else {
		assertType('int|string', $x); // could be never
	}
}
