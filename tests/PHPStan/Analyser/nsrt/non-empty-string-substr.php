<?php // lint >= 8.0

namespace NonEmptyStringSubstr;

use function PHPStan\Testing\assertType;

class Foo
{

	/**
	 * @param non-empty-string $nonEmpty
	 * @param positive-int $positiveInt
	 * @param 1|2|3 $postiveRange
	 * @param -1|-2|-3 $negativeRange
	 */
	public function doSubstr(string $s, $nonEmpty, $positiveInt, $postiveRange, $negativeRange): void
	{
		assertType('string', substr($s, 5));

		assertType('string', substr($s, -5));
		assertType('non-empty-string', substr($nonEmpty, -5));
		assertType('non-empty-string', substr($nonEmpty, $negativeRange));

		assertType('string', substr($s, 0, 5));
		assertType('non-empty-string', substr($nonEmpty, 0, 5));
		assertType('non-empty-string', substr($nonEmpty, 0, $postiveRange));

		assertType('string', substr($nonEmpty, 0, -5));

		assertType('string', substr($s, 0, $positiveInt));
		assertType('non-empty-string', substr($nonEmpty, 0, $positiveInt));
	}

	/**
	 * @param non-empty-string $nonEmpty
	 * @param positive-int $positiveInt
	 * @param 1|2|3 $postiveRange
	 * @param -1|-2|-3 $negativeRange
	 */
	public function doMbSubstr(string $s, $nonEmpty, $positiveInt, $postiveRange, $negativeRange): void
	{
		assertType('string', mb_substr($s, 5));

		assertType('string', mb_substr($s, -5));
		assertType('non-empty-string', mb_substr($nonEmpty, -5));
		assertType('non-empty-string', mb_substr($nonEmpty, $negativeRange));

		assertType('string', mb_substr($s, 0, 5));
		assertType('non-empty-string', mb_substr($nonEmpty, 0, 5));
		assertType('non-empty-string', mb_substr($nonEmpty, 0, $postiveRange));

		assertType('string', mb_substr($nonEmpty, 0, -5));

		assertType('string', mb_substr($s, 0, $positiveInt));
		assertType('non-empty-string', mb_substr($nonEmpty, 0, $positiveInt));

		assertType('lowercase-string&non-empty-string', mb_substr("déjà_vu", 0, $positiveInt));
		assertType("'déjà_vu'", mb_substr("déjà_vu", 0));
		assertType("'déj'", mb_substr("déjà_vu", 0, 3));
	}

	/**
	 * @param non-empty-string $nonEmpty
	 * @param non-falsy-string $nonFalsy
	 * @param positive-int $positiveInt
	 * @param positive-int|null $positiveIntOrNull
	 * @param int<0, max> $nonNegativeInt
	 */
	public function doNegativeOffsetWithLength($nonEmpty, $nonFalsy, int $integer, ?int $integerOrNull, $positiveInt, $positiveIntOrNull, $nonNegativeInt): void
	{
		assertType('string', substr($nonEmpty, -5, $integer));
		assertType('string', substr($nonEmpty, -5, $integerOrNull));
		assertType('string', substr($nonEmpty, -5, $nonNegativeInt));
		assertType('string', substr($nonEmpty, -5, 0));
		assertType('string', substr($nonEmpty, -5, -2));
		assertType('string', substr($nonFalsy, -5, $integer));
		assertType('non-empty-string', substr($nonEmpty, -5, 2));
		assertType('non-empty-string', substr($nonEmpty, -5, $positiveInt));
		assertType('non-empty-string', substr($nonEmpty, -5, $positiveIntOrNull));
		assertType('non-empty-string', substr($nonEmpty, -5, null));
		assertType('non-falsy-string', substr($nonFalsy, -5, 2));
		assertType('non-empty-string', substr($nonFalsy, -5, 1));
		assertType('non-empty-string', substr($nonFalsy, -1, 2));

		assertType('string', mb_substr($nonEmpty, -5, $integer));
		assertType('string', mb_substr($nonEmpty, -5, $integerOrNull));
		assertType('string', mb_substr($nonEmpty, -5, $nonNegativeInt));
		assertType('string', mb_substr($nonEmpty, -5, 0));
		assertType('string', mb_substr($nonEmpty, -5, -2));
		assertType('string', mb_substr($nonFalsy, -5, $integer));
		assertType('non-empty-string', mb_substr($nonEmpty, -5, 2));
		assertType('non-empty-string', mb_substr($nonEmpty, -5, $positiveInt));
		assertType('non-empty-string', mb_substr($nonEmpty, -5, $positiveIntOrNull));
		assertType('non-empty-string', mb_substr($nonEmpty, -5, null));
		assertType('non-falsy-string', mb_substr($nonFalsy, -5, 2));
		assertType('non-empty-string', mb_substr($nonFalsy, -5, 1));
		assertType('non-empty-string', mb_substr($nonFalsy, -1, 2));
	}

}
