<?php
namespace CoverageGapB2FloatLooseEqualsInt;
use function PHPStan\Testing\assertType;

/**
 * @template T of float
 * @param T $x
 */
function templateVsInt($x, int $i): void {
	if ($x == $i) {
		assertType('float<-9.223372036854776E+18, 9.223372036854776E+18>&T of float (function CoverageGapB2FloatLooseEqualsInt\templateVsInt(), argument)', $x);
	}
}

function floatVsInt(float $x, int $i): void {
	if ($x == $i) {
		assertType('float<-9.223372036854776E+18, 9.223372036854776E+18>', $x);
	}
}
