<?php
namespace CoverageGapB2UnknownTraitUse;
use function PHPStan\Testing\assertType;

final class C {
	use NonexistentTrait;

	/** @return positive-int */
	public function get(): int { return 1; }
}

function f(C $c): void {
	assertType('int<1, max>', $c->get());
}
