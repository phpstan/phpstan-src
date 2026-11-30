<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15886Review;

class ByValueParameterReadAfterwards
{

	/** @var list<string> */
	private array $cache = [];

	/**
	 * @param list<string> $tmp
	 * @return list<string>
	 */
	public function run(array $tmp): array
	{
		$this->cache = &$tmp;
		$this->add();
		return $tmp;
	}

	private function add(): void
	{
		$this->cache[] = 'x';
	}

}

class ClosureByRefParameter
{

	/** @var list<string> */
	private array $cache = [];

	public function binder(): \Closure
	{
		/** @param list<string> $forwarded */
		return function (array &$forwarded): void {
			$this->cache = &$forwarded;
		};
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class ForeachByRefValue
{

	/** @var int */
	private int $last = 0;

	/** @param list<int> $items */
	public function bind(array &$items): void
	{
		foreach ($items as &$item) {
			$this->last = &$item;
		}
	}

	public function bump(): void
	{
		$this->last = 5;
	}

}

class TwoBindingsOfThrowawayLocal
{

	/** @var list<string> */
	private array $first = [];

	/** @var list<string> */
	private array $second = [];

	public function bind(): void
	{
		$tmp = [];
		$this->first = &$tmp;
		$this->second = &$tmp;
	}

	public function add(): void
	{
		$this->first[] = 'x';
		$this->second[] = 'y';
	}

}

class PromotedByValueNeverRead
{

	/** @param list<string> $spy */
	public function __construct(private array $spy)
	{
	}

	public function add(): void
	{
		$this->spy[] = 'x';
	}

}
