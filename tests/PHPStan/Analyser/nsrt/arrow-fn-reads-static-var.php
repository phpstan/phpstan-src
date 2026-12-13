<?php
namespace CoverageGapArrowFnReadsStaticVar;

use function PHPStan\Testing\assertType;

function readInAnArrowFunction(): int
{
	static $base = 5;
	assertType('5', $base);
	$add = fn (int $i): int => $i + $base;
	assertType('6', $add(1));

	return $add(1);
}
