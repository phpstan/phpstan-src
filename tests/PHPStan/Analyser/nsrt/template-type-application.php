<?php declare(strict_types = 1);

namespace TemplateTypeApplication;

use function PHPStan\Testing\assertType;

/**
 * @template-covariant T
 * @phpstan-consistent-templates
 */
interface Coll
{

}

/**
 * @template-covariant T
 * @implements Coll<T>
 */
final class Vec implements Coll
{

}

/**
 * @template-covariant T
 * @implements Coll<T>
 */
final class Set implements Coll
{

}

/**
 * @template K
 * @template-covariant V
 * @phpstan-consistent-templates
 */
interface Dict
{

}

/**
 * @template K
 * @template-covariant V
 * @implements Dict<K, V>
 */
final class HashMap implements Dict
{

}

/** @template-covariant T */
interface Loose
{

}

/**
 * @template-covariant T
 * @implements Loose<T>
 */
final class LooseVec implements Loose
{

}

/**
 * @template TColl of Coll
 * @param TColl<int> $c
 * @return TColl<string>
 */
function stringify(Coll $c): Coll
{
	assertType('TColl<int>', $c);
	throw new \Exception();
}

/**
 * @template TColl of Coll
 * @template T
 * @param TColl<T> $c
 * @return TColl<list<T>>
 */
function wrap(Coll $c): Coll
{
	throw new \Exception();
}

/**
 * @template TDict of Dict
 * @template K
 * @template V
 * @param TDict<K, V> $dict
 * @return TDict<V, K>
 */
function flip(Dict $dict): Dict
{
	throw new \Exception();
}

/**
 * @template TColl of Loose
 * @param TColl<int> $c
 * @return TColl<string>
 */
function loose(Loose $c): Loose
{
	// without @phpstan-consistent-templates a LooseVec<string> is not known to exist,
	// so TColl<int> is the bound with the type argument
	assertType('TemplateTypeApplication\Loose<int>', $c);
	throw new \Exception();
}

/**
 * @param Vec<int> $vec
 * @param Set<int> $set
 * @param Coll<int> $coll
 * @param Vec<int>|Set<int> $vecOrSet
 * @param HashMap<string, int> $hashMap
 * @param LooseVec<int> $looseVec
 */
function test(Vec $vec, Set $set, Coll $coll, $vecOrSet, HashMap $hashMap, LooseVec $looseVec): void
{
	assertType('TemplateTypeApplication\Vec<string>', stringify($vec));
	assertType('TemplateTypeApplication\Set<string>', stringify($set));
	assertType('TemplateTypeApplication\Coll<string>', stringify($coll));
	assertType('TemplateTypeApplication\Set<string>|TemplateTypeApplication\Vec<string>', stringify($vecOrSet));
	assertType('TemplateTypeApplication\Vec<list<int>>', wrap($vec));
	assertType('TemplateTypeApplication\Set<list<int>>', wrap($set));
	assertType('TemplateTypeApplication\HashMap<int, string>', flip($hashMap));
	assertType('TemplateTypeApplication\Loose<string>', loose($looseVec));
}
