<?php // lint >= 8.0
declare(strict_types = 1);

namespace Bug15476;

/**
 * @template TKey of array-key
 * @template TValue
 */
final class Box
{
}

interface Factory
{
	/**
	 * @template TKey of array-key
	 * @template TValue
	 * @param iterable<TKey, TValue> $value
	 * @return Box<TKey, TValue>
	 */
	public function box(iterable $value = []): Box;
}

final class Item
{
}

final class Example
{
	public function __construct(private Factory $factory)
	{
	}

	/** @return Box<int, Item> */
	public function deadBranch(Item $item): Box
	{
		if ($item === null) {
			return $this->factory->box();
		}

		return $this->factory->box([$item]);
	}

	/** @return Box<int, Item> */
	public function liveBranch(?Item $item): Box
	{
		if ($item === null) {
			return $this->factory->box();
		}

		return $this->factory->box([$item]);
	}
}
