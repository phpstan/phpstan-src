<?php
namespace CoverageGapB2ArrayMergeUnknownKeyOrder;
use function PHPStan\Testing\assertType;

/**
 * @param array{foo: '1', 0: '2', 1: '3'} $a
 */
function f(array $a): void {
	assertType("array{foo: '1', 0: '2'|'3', 1: '2'|'3'}", array_merge($a));
}
