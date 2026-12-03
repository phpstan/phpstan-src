<?php declare(strict_types = 1);

namespace Bug15942;

use function PHPStan\Testing\assertType;

/** @param mixed $items */
function assignsInBody($items): int
{
	$list = [];
	foreach ($items as $item) {
		$list[] = $item;
	}

	assertType('mixed', $items);
	return count($items) + count($list);
}

/** @param array<string, mixed> $data */
function assignsInBodyOffset(array $data): int
{
	$list = [];
	foreach ($data['items'] as $item) {
		$list[] = $item;
	}

	assertType('mixed', $data['items']);
	return count($data['items']) + count($list);
}
