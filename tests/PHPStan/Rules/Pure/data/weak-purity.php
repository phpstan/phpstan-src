<?php declare(strict_types = 1);

namespace WeakPurity;

final class Holder
{

	/** @var list<int> */
	public array $items = [];

	/** @var list<int> */
	public static array $shared = [];

}

/**
 * @phpstan-pure
 * @param list<int> $items
 * @return list<int>
 */
function sortsLocalCopy(array $items): array
{
	sort($items);
	array_push($items, 1);
	settype($items, 'array');
	preg_match('/a/', 'abc', $matches);
	preg_match_all('/a/', 'abc', $allMatches);

	return $items;
}

/**
 * @phpstan-pure
 * @param list<string> $items
 * @return list<string>
 */
function sortsWithPureCallback(array $items): array
{
	usort($items, static fn (string $a, string $b): int => $a <=> $b);

	return $items;
}

/**
 * @phpstan-pure
 * @param list<string> $items
 * @return list<string>
 */
function sortsWithImpureCallback(array $items): array
{
	usort($items, static function (string $a, string $b): int {
		echo $a;
		return $a <=> $b;
	});

	return $items;
}

/**
 * @phpstan-pure
 */
function sortsProperty(Holder $holder): int
{
	sort($holder->items);

	return 1;
}

/**
 * @phpstan-pure
 */
function sortsStaticProperty(): int
{
	sort(Holder::$shared);

	return 1;
}

/**
 * @phpstan-pure
 */
function sortsSuperglobal(): int
{
	sort($_GET);

	return 1;
}

/**
 * @phpstan-pure
 * @param list<int> $items
 */
function shufflesLocalCopy(array $items): int
{
	shuffle($items);

	return $items[0] ?? 0;
}

/**
 * @phpstan-pure
 * @param non-empty-list<int> $items
 */
function movesPointerOfLocalCopy(array $items): int
{
	$last = end($items);
	reset($items);
	next($items);
	prev($items);

	return (int) $last;
}

/**
 * @phpstan-pure
 */
function asksTheOutsideWorld(string $host, string $file): bool
{
	return gethostbyname($host) !== hash_file('sha256', $file);
}

/**
 * @phpstan-pure
 * @param \Generator<int> $generator
 */
function runsGenerator(\Generator $generator): int
{
	return iterator_count($generator);
}

/**
 * @phpstan-pure
 */
function movesPointerOfProperty(Holder $holder): int
{
	next($holder->items);
	end($holder->items);

	return 1;
}

/**
 * @phpstan-pure
 * @param array<string, Holder> $holders
 */
function writesThroughPropertyOffsets(Holder $holder, array $holders): int
{
	settype($holder->items[0], 'string');
	reset($holders['a']->items);

	return 1;
}

/**
 * @phpstan-pure
 * @param list<int> $data
 */
function multisortsProperty(Holder $holder, array $data): int
{
	array_multisort($holder->items);
	array_multisort($data, $holder->items);

	return 1;
}

final class SortOptions
{

	public int $order = SORT_DESC;

}

/**
 * @phpstan-pure
 * @param list<int> $items
 */
function multisortsLocalCopy(array $items, SortOptions $options): int
{
	array_multisort($items);
	array_multisort($items, $options->order);
	settype($items, 'string');

	return 1;
}

final class MaybeData
{

	/** @var list<int>|null */
	public $items;

}

/**
 * @phpstan-pure
 * @param list<int> $items
 */
function multisortsMaybeArrayProperty(array $items, MaybeData $data): int
{
	array_multisort($items, $data->items);

	return 1;
}
