<?php // lint >= 8.0

declare(strict_types = 1);

namespace UnionReceiverMembersOff;

class Share
{

	/** @param array<string, mixed> $data */
	public function update(array $data): void
	{
	}

}

class Artist
{

	/** @param array<string, mixed> $data */
	public function update(array $data, bool $force): void
	{
	}

}

class TakesInt
{

	public function take(int $value): void
	{
	}

	public static function show(int $value): void
	{
	}

}

class TakesString
{

	public function take(string $value): void
	{
	}

	public static function show(string $value): void
	{
	}

}

class Base
{

}

class Child extends Base
{

	public function childOnly(): void
	{
	}

}

/** @template T of Base */
class Collection
{

	/** @param callable(T): mixed $callback */
	public function each(callable $callback): void
	{
	}

}

class Caller
{

	public function update(Share|Artist $object): void
	{
		$object->update([]);
	}

	public function take(TakesInt|TakesString $object): void
	{
		$object->take(1);
	}

	/** @param class-string<TakesInt>|class-string<TakesString> $class */
	public function show(string $class): void
	{
		$class::show(1);
	}

	/**
	 * @param Collection<Child> $a
	 * @param Collection<Base> $b
	 */
	public function each(Collection $a, Collection $b, bool $c): void
	{
		$items = $c ? $a : $b;
		$items->each(function ($item): void {
			$item->childOnly();
		});
	}

}
