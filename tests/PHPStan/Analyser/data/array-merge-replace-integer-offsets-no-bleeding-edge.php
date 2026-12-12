<?php declare(strict_types = 1);

namespace ArrayMergeReplaceIntegerOffsetsNoBleedingEdge;

use function PHPStan\Testing\assertType;

/** @param array<int|string, string> $other */
function doFoo(array $other): void
{
	// array_merge() renumbers the integer keys from 0, so only the string offset stays known
	assertType("non-empty-array<int<0, max>|string, string>&hasOffset('k')", array_merge([5 => 'a', 'k' => 'b'], $other));
	// array_replace() keeps the integer keys
	assertType("non-empty-array<int|string, string>&hasOffset('k')&hasOffset(5)", array_replace([5 => 'a', 'k' => 'b'], $other));
}
