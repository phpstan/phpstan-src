<?php // lint >= 8.0

declare(strict_types = 1);

namespace NullableCallableGenericReturnType;

/** @template T */
final class Box
{

	/** @param T $value */
	public function __construct(public mixed $value)
	{
	}

	/**
	 * @template TReturn
	 * @param (callable($this): TReturn)|null $callback
	 * @return TReturn|null
	 */
	public function pipe(?callable $callback): mixed
	{
		return $callback === null ? null : $callback($this);
	}

	/**
	 * @template TReturn
	 * @param callable($this): TReturn $callback
	 * @return TReturn
	 */
	public function pipeNonNullable(callable $callback): mixed
	{
		return $callback($this);
	}

}

/** @param array{id: int, name: string|null} $item */
function withNullableValue(array $item): void
{
	(new Box($item))->pipe(fn (Box $box): Box => $box);
	(new Box($item))->pipeNonNullable(fn (Box $box): Box => $box);
}

/** @param array{id: int, name: string} $item */
function withoutNullableValue(array $item): void
{
	(new Box($item))->pipe(fn (Box $box): Box => $box);
	(new Box($item))->pipeNonNullable(fn (Box $box): Box => $box);
}
