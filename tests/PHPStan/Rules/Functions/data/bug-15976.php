<?php // lint >= 8.6

namespace Bug15976;

/** @param list<string> $items */
function run(array $items): mixed
{
	return $items |> array_filter(?, fn (string $item): bool => $item !== '');
}
