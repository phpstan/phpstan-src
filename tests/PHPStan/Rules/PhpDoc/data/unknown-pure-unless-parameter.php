<?php declare(strict_types = 1);

namespace UnknownPureUnlessParameter;

/**
 * @param callable(string): string $cb
 * @pure-unless-callable-is-impure $callback
 */
function unknownCallable(callable $cb): string
{
	return $cb('a');
}

/**
 * @param-out int $count
 * @phpstan-pure-unless-parameter-passed $counter
 */
function unknownPassed(int &$count = 0): void
{
}

/**
 * @param callable(string): string $cb
 * @param-out int $count
 * @pure-unless-callable-is-impure $cb
 * @pure-unless-parameter-passed $count
 */
function known(callable $cb, int &$count = 0): string
{
	return $cb('a');
}

interface Replacer
{

	/**
	 * @param callable(string): string $cb
	 * @pure-unless-callable-is-impure $callback
	 * @pure-unless-parameter-passed $counter
	 */
	public function replace(callable $cb, int &$count = 0): string;

}

trait ReplacerTrait
{

	/** @pure-unless-callable-is-impure $callback */
	public function fromTrait(callable $cb): void
	{
	}

}

class UsesReplacerTrait
{

	use ReplacerTrait;

}
