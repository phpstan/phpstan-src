<?php declare(strict_types = 1);

namespace Bug15835;

final class C
{

	/** @var list<int> */
	public array $items = [3, 1, 2];

	/** @var int|string */
	public $p = 1;

	/** @phpstan-pure */
	public function changeType(): int
	{
		settype($this->p, 'string');
		return 1;
	}

	/** @phpstan-pure */
	public function movePointer(): int
	{
		next($this->items);
		return 1;
	}

	/** @phpstan-pure */
	public function movePointerToEnd(): int
	{
		end($this->items);
		return 1;
	}

	/** @phpstan-pure */
	public function multisort(): int
	{
		array_multisort($this->items);
		return 1;
	}

	/** @phpstan-pure */
	public function sortForComparison(): int
	{
		sort($this->items);
		return 1;
	}

}
