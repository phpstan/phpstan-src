<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug16097Rule;

/** @template T */
class Box
{

	public static function empty(): static
	{
		throw new \LogicException('Not relevant.');
	}

	/** @param callable(T): bool $callback */
	public function filter(callable $callback): void
	{
	}

}

final class ReadonlyHolder
{

	/** @var Box<int> */
	private readonly Box $box;

	public function __construct()
	{
		$this->box = Box::empty();
	}

	public function test(): void
	{
		$this->box->filter(static fn (int $i): bool => $i > 0);
	}

}

final class MutableHolder
{

	/** @var Box<int> */
	private Box $box;

	public function __construct()
	{
		$this->box = Box::empty();
	}

	public function test(): void
	{
		$this->box->filter(static fn (int $i): bool => $i > 0);
	}

}
