<?php declare(strict_types = 1);

namespace Bug15988Types;

use function PHPStan\Testing\assertType;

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
		if (is_array($value)) {
			assertType("array{boolean: bool, type: 'boolean'}|array{items: list<array{name: string, type: 'item', value: Value}>, type: 'sequence'}|array{number: int, type: 'number'}", $value);
		}

		if ($value['type'] === 'number') {
			assertType("array{number: int, type: 'number'}", $value);
		} else {
			assertType("array{boolean: bool, type: 'boolean'}|array{items: list<array{name: string, type: 'item', value: array{boolean: bool, type: 'boolean'}|array{items: list<array{name: string, type: 'item', value: Value}>, type: 'sequence'}|array{number: int, type: 'number'}}>, type: 'sequence'}", $value);
		}
	}

	/** @param Item $item */
	public function viaSwitch(array $item): void
	{
		$value = $item['value'];
		switch ($value['type']) {
			case 'number':
				assertType("array{number: int, type: 'number'}", $value);
				break;
			case 'boolean':
				assertType("array{boolean: bool, type: 'boolean'}", $value);
				break;
			case 'sequence':
				assertType("array{items: list<array{name: string, type: 'item', value: array{boolean: bool, type: 'boolean'}|array{items: list<array{name: string, type: 'item', value: Value}>, type: 'sequence'}|array{number: int, type: 'number'}}>, type: 'sequence'}", $value);
				assertType("array{boolean: bool, type: 'boolean'}|array{items: list<array{name: string, type: 'item', value: Value}>, type: 'sequence'}|array{number: int, type: 'number'}", $value['items'][0]['value']);
				break;
		}
	}

}
