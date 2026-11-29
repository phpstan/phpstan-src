<?php

namespace DependentArrayUnsealed;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-assert array<string, mixed> $value
 */
function assertStringKeys(array $value): void
{
}

/**
 * @phpstan-assert array{a: bool, ...<string, mixed>} $value
 */
function assertShape(array $value): void
{
}

/**
 * @phpstan-assert array{a: bool, foo: mixed, ...<string, mixed>} $value
 */
function assertShapeWithFoo(array $value): void
{
}

/**
 * What builds a shape from another one keeps the template its unsealed key declares
 * for as long as each extra key keeps its value.
 */
class Test
{

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 */
	public function issetNarrowing(array $s): void
	{
		if (isset($s['foo'])) {
			assertType("list<'foo'>", $s['foo']);
		}
		if (array_key_exists('foo', $s)) {
			assertType("list<'foo'>", $s['foo']);
		}
	}

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 */
	public function filter(array $s): void
	{
		assertType("non-empty-list<'foo'>", array_filter($s)['foo']);
		assertType("list<'foo'>", array_filter($s, static fn ($v): bool => $v !== false)['foo']);
	}

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 */
	public function mergeAndReplace(array $s): void
	{
		assertType("list<'foo'>", array_merge($s, ['z' => 1])['foo']);
		assertType("list<'foo'>", array_replace($s, ['z' => 1])['foo']);
	}

	/**
	 * @param array{a: bool, ...<K of string|int, list<K>>} $withIntKeys
	 */
	public function mergeRenumbersIntKeys(array $withIntKeys): void
	{
		// array_merge() renumbers the int keys, which then are not what K was
		assertType('list<int|string>', array_merge($withIntKeys, ['z' => 1])[5]);
		assertType('list<5>', array_replace($withIntKeys, ['z' => 1])[5]);
	}

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 */
	public function unshift(array $s): void
	{
		array_unshift($s, 1);
		assertType("list<'foo'>", $s['foo']);
	}

	/**
	 * @param array{a: bool, ...<K of string|int, list<K>>} $withIntKeys
	 */
	public function unshiftRenumbersIntKeys(array $withIntKeys): void
	{
		array_unshift($withIntKeys, 1);
		assertType('list<int|string>', $withIntKeys[5]);
	}

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 */
	public function filterByKey(array $s): void
	{
		// what is left at each key is what it was there
		assertType("list<'foo'>", array_filter($s, static fn (string $k): bool => $k !== 'x', ARRAY_FILTER_USE_KEY)['foo']);
	}

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 * @param array{a: bool, ...<'x', list<'x'>>} $narrower
	 * @param array{a: bool, ...<string, int>} $other
	 */
	public function unions(array $s, array $narrower, array $other, bool $b): void
	{
		$u = $b ? $s : $narrower;
		assertType("array{a: bool, ...<K of string, list<K>>}", $u);
		assertType("list<'foo'>", $u['foo']);

		// extras of another type leave the array of the bound
		$v = $b ? $s : $other;
		assertType('int|list<string>', $v['foo']);
	}

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 * @param array{a: 1|2, ...<K of string, list<K>>} $split
	 * @param array{a: 1, ...<K of string, list<K>>}|array{a: 2, ...<K of string, list<K>>}|array{a: 3, ...<K of string, list<K>>}|array{a: 4, ...<K of string, list<K>>}|array{a: 5, ...<K of string, list<K>>}|array{a: 6, ...<K of string, list<K>>}|array{a: 7, ...<K of string, list<K>>}|array{a: 8, ...<K of string, list<K>>}|array{a: 9, ...<K of string, list<K>>} $many
	 */
	public function mergedShapes(array $s, array $split, array $many, bool $b): void
	{
		assertType('array{a: 1|2|bool, ...<K of string, list<K>>}', $b ? $split : $s);
		assertType('array{a: 1|2|3|4|5|6|7|8|9, ...<K of string, list<K>>}', $many);
		assertType("list<'foo'>", $many['foo']);
	}

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 */
	public function intersections(array $s): void
	{
		$t = $s;
		assertStringKeys($t);
		assertType("list<'foo'>", $t['foo']);

		$t = $s;
		assertShape($t);
		assertType("list<'foo'>", $t['foo']);

		$t = $s;
		assertShapeWithFoo($t);
		assertType("array{a: bool, foo: list<'foo'>, ...<K of string, list<K>>}", $t);
		assertType("list<'foo'>", $t['foo']);
	}

	/**
	 * @param array{a: bool, ...<K of string, list<K>>} $s
	 * @param array<string, array{}> $emptyLists
	 * @param array<string, int> $ints
	 */
	public function plus(array $s, array $emptyLists, array $ints): void
	{
		assertType("array{a: bool, z: 1|list<'z'>, ...<K of string, list<K>>}", $s + ['z' => 1]);
		assertType("list<'foo'>", ($s + ['z' => 1])['foo']);
		assertType("list<'foo'>", ($s + $emptyLists)['foo']);
		assertType("int|list<string>", ($s + $ints)['foo']);
	}

	/**
	 * @param array{a: bool, ...<string, list<string>>} $unsealed
	 * @param array{a: bool, b?: int} $optional
	 * @param array{z: 1, ...<int, float>} $unsealedRight
	 */
	public function plusKeepsExtras(array $unsealed, array $optional, array $unsealedRight): void
	{
		assertType('array{a: bool, z: 1|list<string>, ...<string, list<string>>}', $unsealed + ['z' => 1]);
		assertType('array{a: true, z: 1}', ['a' => true] + ['z' => 1]);
		assertType('array{a: 1, b: 2, c: 4}', ['a' => 1, 'b' => 2] + ['b' => 3, 'c' => 4]);
		assertType('array{a: bool, b: int}', $optional + ['b' => 2]);
		assertType('array{a: bool, b?: int, z: 1, ...<int, float>}', $optional + $unsealedRight);
		assertType('array{a: bool, z: 1|list<string>, ...<int|string, float|list<string>>}', $unsealed + $unsealedRight);
	}

	/**
	 * @param array{a: int} $sealed
	 * @param array{b: int, ...<K of string, list<K>>} $s
	 */
	public function plusKeepsRightKeyTemplate(array $sealed, array $s): void
	{
		assertType('array{a: int, b: int, ...<K of string, list<K>>}', $sealed + $s);
		assertType("list<'foo'>", ($sealed + $s)['foo']);
	}

	/**
	 * @param array{a: list<'a'>, ...<string, list<string>>}&array{b: list<'b'>|int, ...<K of string, list<K>>} $templateRight
	 * @param array{b: list<'b'>|int, ...<K of string, list<K>>}&array{a: list<'a'>, ...<string, list<string>>} $templateLeft
	 */
	public function intersectKeepsKeyTemplate(array $templateRight, array $templateLeft): void
	{
		assertType("array{b: list<'b'>, a: list<'a'>, ...<K of string, list<K>>}", $templateRight);
		assertType("array{a: list<'a'>, b: list<'b'>, ...<K of string, list<K>>}", $templateLeft);
	}

	/**
	 * @param array<K of string, list<K>> $arr
	 * @param array{a: list<'a'>, ...<K of string, list<K>>} $exact
	 * @param array{a: list<'a'>, ...<K of string, list<string>>} $loose
	 */
	public function unionWithArray(bool $b, array $arr, array $exact, array $loose): void
	{
		assertType('array<K of string, list<K>>', $b ? $arr : $exact);
		assertType("array<K of string, list<K>>|array{a: list<'a'>, ...<K of string, list<string>>}", $b ? $arr : $loose);
	}

}
