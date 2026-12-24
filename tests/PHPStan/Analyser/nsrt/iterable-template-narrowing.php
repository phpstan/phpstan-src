<?php

namespace IterableTemplateNarrowing;

use function is_array;
use function PHPStan\Testing\assertType;

/**
 * @template T of iterable<array-key, object>
 * @param T $items
 */
function afterForeach(iterable $items): void
{
	foreach ($items as $item) {
		assertType('object', $item);
	}

	assertType('T of iterable<(int|string), object> (function IterableTemplateNarrowing\afterForeach(), argument)', $items);
}

/**
 * @template T of iterable<array-key, object>
 * @param T $items
 */
function afterEmptyArrayCheck(iterable $items): void
{
	if ($items !== []) {
		echo 'not empty';
	}

	assertType('T of iterable<(int|string), object> (function IterableTemplateNarrowing\afterEmptyArrayCheck(), argument)', $items);
}

/**
 * @template T of iterable<array-key, object>
 * @param T $items
 */
function afterIsArrayCheck(iterable $items): void
{
	if (is_array($items)) {
		assertType('T of array<object> (function IterableTemplateNarrowing\afterIsArrayCheck(), argument)', $items);
	}

	assertType('T of array<object> (function IterableTemplateNarrowing\afterIsArrayCheck(), argument)|T of Traversable<(int|string), object> (function IterableTemplateNarrowing\afterIsArrayCheck(), argument)', $items);
}
