<?php // lint >= 8.1

declare(strict_types = 1);

namespace GenericCallableAsData;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @template U
	 * @param U $x
	 * @return U
	 */
	public function id($x)
	{
		return $x;
	}

}

class Invokable
{

	/**
	 * @template U
	 * @param U $x
	 * @return U
	 */
	public function __invoke($x)
	{
		return $x;
	}

}

/**
 * @template V
 * @param V $x
 * @return V
 */
function identity($x)
{
	return $x;
}

/**
 * @template T
 * @param array<T> $list
 * @return T
 */
function first(array $list)
{
	return $list[0];
}

/**
 * @template T
 * @param array<T> $list
 * @param T $default
 * @return T
 */
function firstOr(array $list, $default)
{
	return $list[0] ?? $default;
}

/**
 * @template K
 * @template T
 * @param iterable<K, T> $list
 * @return array<K, T>
 */
function toArray(iterable $list): array
{
	return [];
}

/**
 * @template T
 * @param T|null $value
 * @return T
 */
function notNull($value)
{
	return $value;
}

/**
 * @template T
 * @param array{T, string} $shape
 * @param T $other
 * @return T
 */
function shape(array $shape, $other)
{
	return $shape[0];
}

/**
 * @template T
 * @param callable(T): T $callback
 * @param array<T> $list
 * @return T
 */
function apply(callable $callback, array $list)
{
	return $callback($list[0]);
}

/**
 * @template T
 * @param (callable(): T)|null $callback
 * @param T $default
 * @return T
 */
function callOr(?callable $callback, $default)
{
	return $callback !== null ? $callback() : $default;
}

/**
 * @template T
 * @template TFlag of bool
 * @param TFlag $flag
 * @param (TFlag is true ? callable(T): T : int) $callback
 * @param T $value
 * @return T
 */
function conditional(bool $flag, $callback, $value)
{
	return $value;
}

/**
 * @template T
 * @param ($flag is true ? callable(T): T : int) $callback
 * @param T $value
 * @return T
 */
function conditionalForParameter(bool $flag, $callback, $value)
{
	return $value;
}

/**
 * @template T
 * @param ($flag is true ? callable(T): T : T) $callback
 * @return T
 */
function conditionalData(bool $flag, $callback)
{
	throw new \Exception();
}

/**
 * @template V
 * @param V|null $x
 * @return V|null
 */
function optional($x = null)
{
	return $x;
}

/**
 * @template T
 * @param callable(): T $callback
 * @param T $value
 * @return T
 */
function onlyReturned($callback, $value)
{
	return $value;
}

/**
 * @template T
 * @param callable(T): bool $callback
 * @return callable(T): bool
 */
function onlyPassed($callback)
{
	return $callback;
}

/**
 * @template T
 * @template U
 * @template TFlag of bool
 * @param TFlag $flag
 * @param (TFlag is true ? callable(T): T : int) $first
 * @param callable(U): bool $second
 * @return callable(U): bool
 */
function conditionalBeforeCallable(bool $flag, $first, $second)
{
	return $second;
}

function arrays(Foo $foo): void
{
	assertType("'id'|GenericCallableAsData\\Foo", first([$foo, 'id']));
	assertType("1|'id'|GenericCallableAsData\\Foo", firstOr([$foo, 'id'], 1));
	assertType("'id'|'x'|GenericCallableAsData\\Foo", firstOr([$foo, 'id'], 'x'));
	assertType("'id'|GenericCallableAsData\\Foo", firstOr([$foo, 'id'], $foo));
	assertType("array<0|1, 'id'|GenericCallableAsData\\Foo>", toArray([$foo, 'id']));
	assertType('1|GenericCallableAsData\\Foo', shape([$foo, 'id'], 1));
}

function nullable(Foo $foo, Invokable $invokable): void
{
	assertType('GenericCallableAsData\\Invokable', notNull($invokable));
	assertType("array{GenericCallableAsData\\Foo, 'id'}", notNull([$foo, 'id']));
	assertType("'GenericCallableAsData\\\\identity'", notNull('GenericCallableAsData\\identity'));
	assertType('Closure<V of mixed>(V): V', notNull(identity(...)));
}

function callableAndData(Foo $foo): void
{
	assertType("'id'|GenericCallableAsData\\Foo", apply(identity(...), [$foo, 'id']));
	assertType('1', callOr(null, 1));
	assertType('1', conditional(true, identity(...), 1));
	assertType('1', conditional(false, identity(...), 1));
	assertType('1', conditionalForParameter(true, identity(...), 1));
	assertType('1', conditionalForParameter(false, identity(...), 1));
	assertType('callable<V of mixed>(V): bool', conditionalBeforeCallable(false, identity(...), identity(...)));
	assertType('Closure<V of mixed>(V): V', conditionalData(false, identity(...)));
}

function mentionedOnlyOnce(): void
{
	assertType('1|null', onlyReturned(optional(...), 1));
	assertType('callable<V of mixed>(V): bool', onlyPassed(identity(...)));
}
