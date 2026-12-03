<?php // lint >= 8.1

declare(strict_types = 1);

namespace ArrayShapeKeyOrderPhp81;

use function PHPStan\Testing\assertType;

/**
 * @param array{x: 'p', y: 'q'} $k
 * @param list{1, 2} $l
 * @param array{foo: int, bar: string} $a
 */
function functionsWalkingShapeWithKeysInAnyOrder(array $k, array $l, array $a): void
{
	// pairs come in the order the array has its keys
	assertType("non-empty-array<'p'|'q', 1|2>", array_combine($k, $l));

	// the spread array does not know the order of its keys either
	assertType("0|'bar'|'foo'", array_key_first([...$a, 'c']));
}
