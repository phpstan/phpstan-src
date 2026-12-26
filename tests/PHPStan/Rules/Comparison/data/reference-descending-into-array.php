<?php declare(strict_types = 1);

namespace ReferenceDescendingIntoArray;

/**
 * @param iterable<string, mixed> $rows
 * @return array<mixed>
 */
function doFoo(iterable $rows): array
{
	$data = [];
	foreach ($rows as $path => $value) {
		$cursor = &$data;
		foreach (explode('.', $path) as $segment) {
			if (!is_array($cursor)) {
				$cursor = [];
			}
			$cursor[$segment] ??= [];
			$cursor = &$cursor[$segment];
		}
		$cursor = $value;
		unset($cursor);
	}

	return $data;
}
