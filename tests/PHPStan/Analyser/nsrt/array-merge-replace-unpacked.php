<?php declare(strict_types = 1);

namespace ArrayMergeReplaceUnpacked;

use function PHPStan\Testing\assertType;

function unionOfArgumentLists(bool $b): void
{
	$args = $b ? [['a' => 1]] : [['a' => 1], ['b' => 2]];
	assertType('array{a: 1, b?: 2}', array_merge(...$args));
	assertType('array{a: 1, b?: 2}', array_replace(...$args));
	assertType('array{k: 0, a: 1, b?: 2}', array_merge(['k' => 0], ...$args));

	$swapped = $b ? [['a' => 1], ['b' => 2]] : [['b' => 2], ['a' => 1]];
	assertType("'a'|'b'", array_key_first(array_merge(...$swapped)));

	$values = $b ? [['a' => 1]] : [['a' => 2]];
	assertType('array{a: 1}|array{a: 2}', array_merge(...$values));
}

function optionalArgument(bool $b): void
{
	$args = [['a' => 1]];
	if ($b) {
		$args[] = ['b' => 2];
	}
	assertType('array{a: 1, b?: 2}', array_merge(...$args));
}

/**
 * @param array<int, string> $strings
 * @param array<string, int> $general
 * @param list<list{string}> $lists
 * @param list<array<string, string>> $stringMaps
 */
function optionalArgumentAfterGeneralArray(bool $b, array $strings, array $general, array $lists, array $stringMaps): void
{
	// the arrays that may not come still bring their keys and values
	assertType('array<int<0, max>|string, int|string>', array_merge($general, ...$lists));
	assertType('array<string, int|string>', array_replace($general, ...$stringMaps));

	$args = [['a' => 1]];
	if ($b) {
		$args[] = ['x' => 2];
	}
	// the optional second array can overwrite 'x'
	assertType("array{x: 1|2|string, a: 1, ...<'x'|int, 2|string>}", array_merge(['x' => 1], $strings, ...$args));
}

/**
 * @param array{0: array{a: 1}, 1: array{b: 2}} $unknownOrder
 * @param array{0: array{a: 1}, ...<int, array{b: 2}>} $unsealed
 */
function argumentsInNoKnownOrder(array $unknownOrder, array $unsealed): void
{
	// the shape does not say in which order its entries come
	assertType("'a'|'b'|null", array_key_first(array_merge(...$unknownOrder)));
	assertType('array{a?: 1, b?: 2}', array_merge(...$unsealed));
}

/**
 * @param list<list{int}> $lists
 * @param list<array{a: int}> $shapes
 * @param non-empty-list<array{a: 1}|array{b: 2}> $mixedShapes
 * @param list<array{a: int, 5: int}> $integerKeys
 * @param list<array{x: int, 0: int}> $overwriting
 * @param list<array<string, int>> $general
 */
function anyNumberOfArrays(array $lists, array $shapes, array $mixedShapes, array $integerKeys, array $overwriting, array $general): void
{
	// each list appends its value
	assertType('list<int>', array_merge(...$lists));
	assertType('non-empty-list<int>', array_merge([9], ...$lists));
	assertType('array{0?: int}', array_replace(...$lists));
	assertType('array{a?: int}', array_merge(...$shapes));
	// the arrays can come in any order
	assertType("list{0?: 'a'|'b', 1?: 'a'|'b'}", array_keys(array_merge(...$mixedShapes)));
	// the first array places 'a', and the arrays bring only one more key
	assertType("'a'", array_key_first(array_merge(['a' => 1], ...$mixedShapes)));
	assertType("'a'", array_key_first(array_merge(['a' => 1, 'b' => 2], ...$mixedShapes)));
	// the integer keys are renumbered, so 5 is not a key of the result
	assertType("array<'a'|int<0, max>, int>", array_merge(...$integerKeys));
	// the arrays can overwrite 'x' even when there may be none
	assertType("non-empty-array<'x'|int<0, max>, int>&hasOffsetValue('x', int)", array_merge(['x' => 1, 0 => 0], ...$overwriting));
	assertType("non-empty-array<string, int>&hasOffsetValue('z', int)", array_merge(['z' => 0], ...$general));
	assertType('non-empty-array<0|1|string, int>', array_merge([1, 2], ...$general));
	assertType("non-empty-array<int<0, max>|string, 'a'|int>", array_merge([5 => 'a'], ...$general));
}
