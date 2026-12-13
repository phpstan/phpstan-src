<?php
namespace CoverageGapB2ArrayColumnUnsealedMaybeColumn;
use function PHPStan\Testing\assertType;

/**
 * @param array{a: array{v: 1}, ...<string, array{v?: 2}>} $rows
 */
function f(array $rows): void {
	assertType('list<1|2>', array_column($rows, 'v')); // could be non-empty-list<1|2>
}
