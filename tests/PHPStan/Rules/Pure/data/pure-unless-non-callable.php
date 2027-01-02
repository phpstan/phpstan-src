<?php declare(strict_types = 1);

namespace PureUnlessNonCallable;

/** @pure-unless-callable-is-impure $n */
function nativeInt(int $n): int
{
	return $n;
}

/**
 * @param int|false $n
 * @pure-unless-callable-is-impure $n
 */
function phpDocUnion($n): int
{
	return (int) $n;
}

class Foo
{

	/** @pure-unless-callable-is-impure $n */
	public function nativeInt(int $n): int
	{
		return $n;
	}

}

interface Bar
{

	/** @pure-unless-callable-is-impure $n */
	public function nativeInt(int $n): int;

}

class Baz implements Bar
{

	public function nativeInt(int $n): int
	{
		return $n;
	}

}

/**
 * @param int|(pure-callable(): int) $n
 * @pure-unless-callable-is-impure $n
 */
function maybeCallable($n): int
{
	return is_int($n) ? $n : $n();
}

/**
 * @param (pure-callable(): int)|(callable(): string) $f
 * @pure-unless-callable-is-impure $f
 */
function pureOrImpureCallable(callable $f): int|string
{
	return $f();
}
