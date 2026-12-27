<?php declare(strict_types = 1);

namespace Bug15956;

function sizeof(array $values): int
{
	return 2;
}

/** @param array<array-key, 1> $processed */
function pick(array $processed): void
{
	$options = [];
	foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'm', 'n', 'o', 'p'] as $option) {
		if (array_key_exists($option, $processed)) {
			$options[] = $processed[$option];
		}
	}

	if (sizeof($options) > 1) {
		echo $options[1];
	}

	if (count($options) > 1) {
		echo $options[1];
		echo $options[2];
		echo $options[array_pop($options)];
		echo $options[1];
	}

	if (count($processed) > 1) {
		echo $processed[1];
	}
}
