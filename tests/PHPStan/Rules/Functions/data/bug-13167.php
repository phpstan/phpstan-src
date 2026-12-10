<?php declare(strict_types = 1);

namespace Bug13167;

use Generator;
use Traversable;
use function PHPStan\dumpType;
use function PHPStan\Testing\assertType;


/**
* @template T
* @param Traversable<T> $value
* @return Generator<list<T>>
*/
function takeTraversable(Traversable $value): Generator {
	$r = [];

	foreach ($value as $v) {
		$r[] = $v;
	}

	yield $r;
}

/**
* @template T
* @param array<T> $value
* @return Generator<list<T>>
*/
function takeArray(array $value): Generator {
	$r = [];

	foreach ($value as $v) {
		$r[] = $v;
	}

	yield $r;
}

/**
* @template T
* @param iterable<T> $value
* @return Generator<list<T>>
*/
function castIterable(iterable $value): Generator {
	if($value instanceof Traversable) {
		return takeTraversable($value);
	}

	return takeArray($value);
}