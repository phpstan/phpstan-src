<?php declare(strict_types = 1);

namespace AssignmentInTrackedOffset;

use function array_key_exists;
use function PHPStan\Testing\assertType;

/** @param array<string, string> $map */
function assignedInBothOperands(array $map, string $name, string $other): void
{
	if (isset($map[$a = $name]) || isset($map[$b = $other])) {
		echo 1;
	}

	$c = $name;
	assertType('string', $c);
}

/** @param array<int, string> $map */
function assignedInNestedConditions(int $i, int $j, array $map): void
{
	if (!array_key_exists($k0 = $i, $map)) {
		if (array_key_exists($k1 = $i, $map) || array_key_exists($k2 = $j, $map)) {
			echo 1;
		}
	}
	if (array_key_exists($k3 = $i, $map)) {
		assertType('int', $k3);
	}
}

/**
 * @param array{a?: int, b: string} $shape
 * @param array<string, int|null> $map
 */
function narrowedByAssignedOffset(array $shape, array $map): void
{
	if (isset($shape[$key = 'a'])) {
		assertType('array{a: int, b: string}', $shape);
		assertType('int', $shape[$key]);
	}

	$key = 'x';
	if (isset($map[$key = $key . 'y'])) {
		assertType("non-empty-array<string, int|null>&hasOffsetValue('xy', int)", $map);
		assertType('int', $map[$key]);
	}
}

/** @param array<string, int> $map */
function writtenToAssignedOffset(array $map): void
{
	$key = 'x';
	$map[$key .= 'y'] = 5;
	assertType("non-empty-array<string, int>&hasOffsetValue('xy', 5)", $map);
}
