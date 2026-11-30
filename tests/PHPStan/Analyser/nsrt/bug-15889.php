<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15889;

use Closure;
use function PHPStan\Testing\assertType;

/**
 * @template A
 * @template B
 * @template C
 * @param callable(A): B $f
 * @param callable(B): C $g
 * @return Closure(A): C
 */
function compose(callable $f, callable $g): Closure
{
	return fn ($a) => $g($f($a));
}

/**
 * @template T
 * @param T $x
 * @return T
 */
function identity(mixed $x): mixed
{
	return $x;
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
 * @template T
 * @template U
 * @template V
 * @param callable(T): U $f
 * @param callable(U): V $g
 * @return Closure(T): V
 */
function composeWithClashingNames(callable $f, callable $g): Closure
{
	return fn ($a) => $g($f($a));
}

/**
 * @template A
 * @template B
 * @template X
 * @template Y
 * @param callable(A): X $f
 * @param callable(B): Y $g
 * @return Closure(A, B): array{X, Y}
 */
function both(callable $f, callable $g): Closure
{
	return fn ($a, $b) => [$f($a), $g($b)];
}

/**
 * @template A
 * @template B
 * @param callable(A): B $f
 * @return B
 */
function callWithNothing(callable $f): mixed
{
	throw new \LogicException();
}

function (): void {
	$f = compose(identity(...), identity(...));
	assertType('Closure<T of mixed>(T): T', $f);
	assertType('5', $f(5));

	$g = compose(identity(...), fn (int $i): string => (string) $i);
	assertType('Closure(int): decimal-int-string', $g);

	$h = identity(identity(...));
	assertType('Closure<T of mixed>(T): T', $h);
	assertType('5', $h(5));

	// identity's T is renamed apart from the T of the called function
	assertType('Closure<T2 of mixed>(T2): list<T2>', composeWithClashingNames(identity(...), toList(...)));

	// the T of each callable stays its own
	assertType('Closure<T of mixed, T2 of mixed>(T, T2): array{T, list<T2>}', both(identity(...), toList(...)));

	// a free template no returned callable can bind resolves to its bound
	assertType('mixed', callWithNothing(identity(...)));
};
