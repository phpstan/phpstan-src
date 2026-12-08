<?php // lint >= 8.6

namespace Bug15976;

/** @param list<string> $items */
function run(array $items): mixed
{
	return $items |> array_filter(?, fn (string $item): bool => $item !== '');
}

/**
 * @param list<string> $items
 * @param array<string, int> $map
 */
function closures(array $items, array $map): void
{
	$a = array_filter($items, fn (string $item): bool => true, ?);
	$b = array_filter($map, fn (int $value): bool => true, ?);
	$c = array_filter(mode: ARRAY_FILTER_USE_KEY, array: $map, callback: fn (string $key): bool => true, ...);
	$d = array_map(fn (string $item): int => strlen($item), ?);
	$e = array_find(?, fn (string $item): bool => true);
	$f = array_walk(?, function (string &$item, int $key): void {});
	$g = preg_replace_callback('/(a)/', fn (array $matches): string => $matches[1], ?);
}
