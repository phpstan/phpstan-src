<?php declare(strict_types = 1);

namespace TemplateUnionNakedAndNested;

use function PHPStan\Testing\assertType;

/**
 * @template T
 * @param array<T|array<T>> $a
 * @return T
 */
function flattenOne(array $a)
{
	throw new \Exception();
}

/**
 * @template T
 * @param T|list<T> $a
 * @return T
 */
function oneOrMany($a)
{
	throw new \Exception();
}

/**
 * @param array<int|array<string>> $mixedDepth
 * @param int|list<string> $intOrStrings
 * @param list<string> $strings
 */
function doFoo(array $mixedDepth, $intOrStrings, array $strings): void
{
	assertType('1|2', flattenOne([1, [2]]));
	assertType("1|2|'x'", flattenOne([1, 'x', [2]]));
	assertType('2', flattenOne([[2]]));
	assertType('1', flattenOne([1]));
	assertType('int|string', flattenOne($mixedDepth));

	// the list is what list<T> takes, the int is what T takes
	assertType('int|string', oneOrMany($intOrStrings));
	assertType('string', oneOrMany($strings));
	assertType('1', oneOrMany(1));
}
