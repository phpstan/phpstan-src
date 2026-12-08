<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15415Rule;

/**
 * @template TKey of array-key
 * @template TValue
 */
final class Coll
{
	/**
	 * @template TNewKey of array-key
	 * @param callable(TValue): TNewKey $callback
	 * @return Coll<TNewKey, TValue>
	 */
	public function keyBy(callable $callback): Coll
	{
		return new Coll();
	}
}

/**
 * @template T
 * @param callable(): T $callback
 * @return T
 */
function run(callable $callback): mixed
{
	return $callback();
}

final class Test
{
	/**
	 * @param Coll<int, int> $c
	 * @return Coll<string, int>
	 */
	public function blockClosure(Coll $c): Coll
	{
		return run(function () use ($c): Coll {
			return $c->keyBy(fn (int $i): string => $i > 0 ? 'positive' : 'negative');
		});
	}

	/**
	 * @param Coll<int, int> $c
	 * @return Coll<string, int>
	 */
	public function arrowFunction(Coll $c): Coll
	{
		return run(fn (): Coll => $c->keyBy(fn (int $i): string => $i > 0 ? 'positive' : 'negative'));
	}

	/**
	 * @param Coll<int, int> $c
	 * @return Coll<string, int>
	 */
	public function direct(Coll $c): Coll
	{
		return $c->keyBy(fn (int $i): string => $i > 0 ? 'positive' : 'negative');
	}

	/**
	 * @param Coll<int, int> $c
	 * @return Coll<string, int>
	 */
	public function closureInVariable(Coll $c): Coll
	{
		$f = function () use ($c): Coll {
			return $c->keyBy(fn (int $i): string => $i > 0 ? 'positive' : 'negative');
		};

		return $f();
	}

	/**
	 * @param Coll<int, int> $c
	 * @return Coll<string, int>
	 */
	public function staticVariable(Coll $c): Coll
	{
		static $cached = null;
		$cached ??= $c->keyBy(fn (int $i): string => $i > 0 ? 'positive' : 'negative');

		return $cached;
	}
}
