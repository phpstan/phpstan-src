<?php declare(strict_types = 1);

namespace Bug16051;

use function PHPStan\Testing\assertType;

/** @param list<string> $items */
function describeItems(array $items): string
{
	if (count($items) === 0) {
		$text = '';
	} elseif (count($items) === 1) {
		$text = $items[0];
	} elseif (count($items) <= 3) {
		$text = implode(', ', $items);
	} else {
		$text = count($items) . ' items';
	}

	if ($text !== '') {
		assertType('int<1, max>', count($items));
		if (count($items) === 1) {
			assertType('array{string}', $items);
			return 'one: ' . $text;
		}
	}

	return $text;
}
