<?php declare(strict_types = 1);

namespace RecursiveLoopTypesOff;

use function PHPStan\Testing\assertType;

/** @param list<int> $items */
function linkedList(array $items): void
{
	$node = null;
	foreach ($items as $item) {
		$node = ['value' => $item, 'next' => $node];
	}
	assertType('array{value: int, next: array{value: int, next: array{value: int, next: array{value: int, next: mixed}|null}|null}|null}|null', $node);
}
