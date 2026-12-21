<?php
namespace CoverageGapB2RecursiveClosureByRefSelf;
use function PHPStan\Testing\assertType;

$factorial = function (int $x) use (&$factorial): int {
	if ($x === 1) {
		return 1;
	}

	return $x * $factorial($x - 1);
};

assertType('int', $factorial(5));
