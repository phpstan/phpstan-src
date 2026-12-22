<?php declare(strict_types = 1);

namespace App;

final class Cart
{

	/** @var list<int> */
	private array $prices = [];

	public function add(int $price): void
	{
		$this->prices[] = $price;
	}

	public function total(): int
	{
		return array_sum($this->prices);
	}

}
