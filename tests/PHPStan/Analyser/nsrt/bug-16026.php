<?php // lint >= 8.0

declare(strict_types=1);

namespace Bug16026;

use function PHPStan\Testing\assertType;

/** @template T */
interface Query {}

/**
 * @template T
 * @implements Query<T>
 */
class CacheableQuery implements Query {
	public function hit(): void {}
}

/** @template T */
final class Box {
	/** @param T $v */
	public function __construct(public $v) {}
}

/**
 * @param Query<string> $q
 * @return Box<Query<string>>
 */
function box(Query $q): Box {
	if ($q instanceof CacheableQuery) {
		$q->hit();
	}
	assertType('Bug16026\Query<string>', $q);
	return new Box($q);
}

/**
 * @template T
 * @template U
 * @extends Query<T>
 */
interface Pair extends Query {}

/** @template-covariant T */
interface ReadOnlyQuery {}

/**
 * @template T
 * @extends ReadOnlyQuery<T>
 */
interface Cell extends ReadOnlyQuery {}

/**
 * @param Query<int> $query
 * @param Query<int>|Query<string> $union
 * @param ReadOnlyQuery<string> $readOnly
 * @param Pair<int, string> $pair
 */
function shapes(Query $query, Query $union, ReadOnlyQuery $readOnly, Pair $pair): void {
	if ($query instanceof Pair) {
	}
	assertType('Bug16026\Query<int>', $query);

	if ($union instanceof CacheableQuery) {
	}
	assertType('Bug16026\Query<int>|Bug16026\Query<string>', $union);

	if ($readOnly instanceof Cell) {
		assertType('Bug16026\Cell<covariant string>', $readOnly);
	}
	assertType('Bug16026\ReadOnlyQuery<string>', $readOnly);

	if (!$query instanceof Pair) {
		if (rand(0, 1)) {
			$query = $pair;
		}
		// a Query<int> can still be a Pair<int, X> other than Pair<int, string>
		assertType('Bug16026\Query~(Bug16026\Pair~Bug16026\Pair<int, string>)<int>', $query);
	}
}

/** @return Box<covariant Query<int>> */
function covariantBox(): Box {
	return new Box(new CacheableQuery());
}

function closureReturningCovariantBox(): void {
	$f = static fn (): Box => covariantBox();
	assertType('static-Closure(): Bug16026\Box<covariant Bug16026\Query<int>>', $f);
}
