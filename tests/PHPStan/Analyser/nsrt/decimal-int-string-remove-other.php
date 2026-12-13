<?php
namespace CoverageGapB1DecimalIntStringRemoveOther;

use function PHPStan\Testing\assertType;

/** @param decimal-int-string $dec */
function f(string $dec): void
{
	if ($dec !== '5') {
		assertType('decimal-int-string', $dec);
	}
	if ($dec !== '0') {
		assertType('decimal-int-string&non-falsy-string', $dec);
	}
}
