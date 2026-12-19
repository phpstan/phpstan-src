<?php declare(strict_types = 1);

namespace Bug16055;

use function PHPStan\Testing\assertType;

/** @param array<array{id: int|null}> $rows */
function choose(array $rows, bool $available): void
{
	$first = count($rows) > 0 ? array_shift($rows) : null;
	$id = $first === null ? null : $first['id'];

	if ($id !== null && !$available) {
		assertType('int', $id);
		$id = null;
	}

	assertType('int|null', $id);
}

/** @param array<array{id: int|null}> $rows */
function shiftedArrayMayBeEmpty(array $rows): void
{
	$first = count($rows) > 0 ? array_shift($rows) : null;
	if ($first !== null) {
		assertType('array<array{id: int|null}>', $rows);
	}
}

/** @param array<array{id: int|null}> $rows */
function poppedArrayMayBeEmpty(array $rows): void
{
	$last = count($rows) > 0 ? array_pop($rows) : null;
	if ($last !== null) {
		assertType('array<array{id: int|null}>', $rows);
	}
}

/** @param list<int> $rows */
function reassignedInElseArm(array $rows): void
{
	$first = count($rows) === 0 ? null : ($rows = []);
	if ($first !== null) {
		assertType('array{}', $rows);
	}
}

/** @param array<array{id: int|null}> $rows */
function untouchedArrayStaysNonEmpty(array $rows): void
{
	$first = count($rows) > 0 ? reset($rows) : null;
	if ($first !== null) {
		assertType('non-empty-array<array{id: int|null}>', $rows);
	}
}
