<?php declare(strict_types = 1);

namespace Bug15882;

use function PHPStan\Testing\assertType;

/**
 * @param mixed $all
 * @return list<mixed>
 */
function packages($all): array
{
	return array_reduce($all, function ($found, $item) {
		if (isset($item['p'])) {
			$found[] = $item['p'];
		}
		assertType('list<mixed~null>', $found);

		return $found;
	}, []);
}

/** @param non-empty-array<\stdClass>|\stdClass $rows */
function byOrder($rows): void
{
	$byOrder = array_reduce($rows, function ($collection, $row) {
		$collection[$row->order_id][] = $row;
		return $collection;
	});
	assertType('non-empty-array<non-empty-list<stdClass>>', $byOrder);
	foreach ($byOrder as $items) {
	}
}

/** @param array<\stdClass>|\stdClass $rows */
function maybeEmptyByOrder($rows): void
{
	$byOrder = array_reduce($rows, function ($collection, $row) {
		$collection[$row->order_id][] = $row;
		return $collection;
	});
	assertType('non-empty-array<non-empty-list<stdClass>>|null', $byOrder);
}
