<?php // lint >= 8.0
namespace CoverageGapMagicPropertyOffsetIsset;

use function PHPStan\Testing\assertType;

/** @property int|array{retry_in: int} $p */
final class Bag
{
	public function __get(string $name): mixed
	{
		return ['retry_in' => 1];
	}

	public function __isset(string $name): bool
	{
		return false;
	}
}

function f(Bag $bag): void
{
	if (!isset($bag->p['retry_in'])) {
		assertType('array{retry_in: int}|int', $bag->p); // could be int
	} else {
		assertType('array{retry_in: int}', $bag->p);
	}
}
