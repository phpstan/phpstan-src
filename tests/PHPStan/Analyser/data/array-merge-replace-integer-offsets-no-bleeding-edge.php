<?php declare(strict_types = 1);

namespace ArrayMergeReplaceIntegerOffsetsNoBleedingEdge;

use function PHPStan\Testing\assertType;

/** @param array<int|string, string> $other */
function doFoo(array $other): void
{
	// array_merge() renumbers the integer keys, so only the string offset stays known
	assertType("non-empty-array<int|string, string>&hasOffset('k')", array_merge([5 => 'a', 'k' => 'b'], $other));
	// array_replace() keeps the integer keys
	assertType("non-empty-array<int|string, string>&hasOffset('k')&hasOffset(5)", array_replace([5 => 'a', 'k' => 'b'], $other));
}

function plainArray(array $data, int $id): void
{
	// a plain array keeps its implicit key type, which any array type accepts
	assertType("non-empty-array&hasOffsetValue('form_id', int)", array_merge($data, ['form_id' => $id]));
}
