<?php

declare(strict_types = 1);

namespace Bug15917;

use function PHPStan\Testing\assertType;

interface Capacity
{
	public function date(): \DateTimeImmutable;

	public function rooms(): int;
}

/**
 * @param list<Capacity> $results
 * @return array<int, int>
 */
function simpleCounts(array $results): array
{
	$simpleResults = array_fill(0, 14, 0);
	foreach ($results as $capacity) {
		assertType('array{int, int, int, int, int, int, int, int, int, int, int, int, int, int}', $simpleResults);
		$day = (int) $capacity->date()->format('z');
		if ($simpleResults[$day] === 0) {
			$simpleResults[$day] = $capacity->rooms();
			assertType('array{int, int, int, int, int, int, int, int, int, int, int, int, int, int}', $simpleResults);
		}
	}

	return $simpleResults;
}

/** @param array{0, 'a', 0} $a */
function writeToExistingOffset(array $a, int $i, int $v): void
{
	if ($a[$i] === 0) {
		$a[$i] = $v;
		assertType("array{int, 'a'|int, int}", $a);
	}
}

/** @param array{x?: 0, y: 1, 2: 0} $a */
function writeToExistingStringOffset(array $a, string $s, int $v): void
{
	if ($a[$s] === 1) {
		$a[$s] = $v;
		assertType('array{x?: int, y: int, 2: 0}', $a);
	}
}
