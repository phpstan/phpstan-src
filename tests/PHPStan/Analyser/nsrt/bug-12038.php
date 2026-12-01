<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug12038;

use function PHPStan\Testing\assertType;

/**
 * @template X
 * @template Y
 * @template Z
 *
 * @param callable(X, Y): Z $fn
 * @return callable(Y, X): Z
 */
function flip(callable $fn): callable
{
	return fn ($y, $x) => $fn($x, $y);
}

/**
 * @template A
 * @template B
 *
 * @param list<A> $fa
 * @param list<B> $fb
 * @return list<array{A, B}>
 */
function zip(array $fa, array $fb): array
{
	$result = [];
	foreach ($fa as $i => $a) {
		$result[] = [$a, $fb[$i]];
	}

	return $result;
}

/**
 * @template A
 * @template B
 * @template C
 *
 * @param callable(A): B $ab
 * @param callable(B): C $bc
 * @return callable(A): C
 */
function compose(callable $ab, callable $bc): callable
{
	return fn($a) => $bc($ab($a));
}

/**
 * @template T
 * @param T $a
 * @return list<T>
 */
function toList(mixed $a): array
{
	return [$a];
}

/**
 * @template V
 * @param V $a
 * @return array{boxed: V}
 */
function box(mixed $a): array
{
	return ['boxed' => $a];
}

function (): void {
	$flipZip = flip(zip(...));
	assertType('callable<A of mixed, B of mixed>(list<B>, list<A>): list<array{A, B}>', $flipZip);
	assertType('list<array{1, \'a\'}>', $flipZip(['a'], [1]));

	assertType('callable<T of mixed>(T): array{boxed: list<T>}', compose(toList(...), box(...)));
	assertType('callable<V of mixed>(V): list<array{boxed: V}>', compose(box(...), toList(...)));
	assertType('array{boxed: list<5>}', compose(toList(...), box(...))(5));
};

/**
 * @template X
 * @template Y
 * @template Z
 *
 * @param (callable(X, Y): Z)|null $fn
 * @return callable(Y, X): Z
 */
function flipNullable(?callable $fn): callable
{
	if ($fn === null) {
		throw new \InvalidArgumentException();
	}

	return fn ($y, $x) => $fn($x, $y);
}

/**
 * @param (\Closure<A, B>(list<A>, list<B>): list<array{A, B}>)|null $zipOrNull
 */
function maybeCallable(?\Closure $zipOrNull): void
{
	assertType('callable<A of mixed, B of mixed>(list<B>, list<A>): list<array{A, B}>', flipNullable(zip(...)));
	assertType('callable<A of mixed, B of mixed>(list<B>, list<A>): list<array{A, B}>', flipNullable($zipOrNull));
}
