<?php
namespace CoverageGapB2StaticGettype;
use function PHPStan\Testing\assertType;

class Inv {
	public function test(): void {
		assertType("'object'", gettype($this));
	}
}
