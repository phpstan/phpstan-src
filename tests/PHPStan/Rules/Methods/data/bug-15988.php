<?php

declare(strict_types=1);

namespace Bug15988;

/**
 * @phpstan-type Num array{number: int, type: 'number'}
 * @phpstan-type Flag array{boolean: bool, type: 'boolean'}
 * @phpstan-type Item array{name: string, type: 'item', value: Value}
 * @phpstan-type Seq array{items: list<Item>, type: 'sequence'}
 * @phpstan-type Value Num|Flag|Seq
 */
final class Narrowing
{
	/** @param Value $value */
	public function direct(array $value): void
	{
		if ($value['type'] === 'number') {
			$this->num($value);
		}
	}

	/** @param Item $item */
	public function viaIf(array $item): void
	{
		$value = $item['value'];
		if ($value['type'] === 'number') {
			$this->num($value);
		}
	}

	/** @param Item $item */
	public function viaSwitch(array $item): void
	{
		$value = $item['value'];
		switch ($value['type']) {
			case 'number': $this->num($value); break;
			case 'boolean': $this->flag($value); break;
			case 'sequence': $this->seq($value); break;
		}
	}

	/** @param Num $v */
	private function num(array $v): void {}

	/** @param Flag $v */
	private function flag(array $v): void {}

	/** @param Seq $v */
	private function seq(array $v): void {}
}

