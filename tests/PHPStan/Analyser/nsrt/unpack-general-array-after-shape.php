<?php // lint >= 8.1
namespace CoverageGapUnpackGeneralArrayAfterShape;

use function PHPStan\Testing\assertType;

/**
 * @param array<int, 4> $a
 * @param list<5> $b
 * @param array<array-key, 6> $c
 */
function f(array $a, array $b, array $c): void
{
	$shape = ['foo' => 1, 'bar' => 2, 10 => 3];

	$x = [...$a, ...$b, ...$c, ...$shape];
	$y = [...$shape, ...$a, ...$b, ...$c];

	assertType("non-empty-array<1|2|3|4|5|6>&hasOffsetValue('bar', 2)&hasOffsetValue('foo', 1)", $x);
	assertType('non-empty-array<1|2|3|4|5|6>', $y); // could be non-empty-array<1|2|3|4|5|6>&hasOffset('bar')&hasOffset('foo')&hasOffsetValue(0, 3)
}
