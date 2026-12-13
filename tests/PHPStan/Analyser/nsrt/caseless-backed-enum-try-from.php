<?php // lint >= 8.1
namespace CoverageGapB2CaselessBackedEnumFrom;
use function PHPStan\Testing\assertType;

enum Nothing: string {
}

function f(string $s): void {
	assertType('null', Nothing::tryFrom($s));
}
