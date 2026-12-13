<?php // lint >= 8.0
namespace CoverageGapCoalesceLeftSideEffectOffset;

use function PHPStan\Testing\assertType;

/** @param array<int, string|null> $values */
function f(array $values): void
{
	$index = 0;
	$value = $values[$index++] ?? throw new \RuntimeException();
	assertType('1', $index);
	assertType('string', $value);
}
