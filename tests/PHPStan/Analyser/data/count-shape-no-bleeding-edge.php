<?php declare(strict_types = 1);

namespace CountShapeNoBleedingEdge;

use function PHPStan\Testing\assertType;

/**
 * @param array{a: int, b?: string} $a
 */
function maybeUnsealedShape(array $a): void
{
	// without bleeding edge the shape can have keys it does not list, so they can make up the count
	if (count($a) === 2) {
		assertType('array{a: int, b?: string}', $a);
	}
}
