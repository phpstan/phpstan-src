<?php
namespace CoverageGapB2UnknownClassInIntersection;
use function PHPStan\Testing\assertType;

interface HasName { public function name(): string; }

/** @param HasName&NonexistentThing $x */
function f($x): void {
	assertType('string', $x->name());
}
