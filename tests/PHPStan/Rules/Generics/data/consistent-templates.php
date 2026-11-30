<?php declare(strict_types = 1);

namespace ConsistentTemplates;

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
class Vec implements Coll
{

}

/**
 * @template T of int
 * @implements Coll<T>
 */
class IntBoundVec implements Coll
{

}

/**
 * @implements Coll<int>
 */
final class IntVec implements Coll
{

}

/**
 * @template K
 * @template V
 * @implements Coll<V>
 */
final class Dict implements Coll
{

}

/**
 * @template T
 * @implements Coll<list<T>>
 */
final class Wrapped implements Coll
{

}

/**
 * @template-covariant U
 * @extends Vec<U>
 */
final class RenamedVec extends Vec
{

}

/**
 * @template-covariant T of object
 * @extends Vec<T>
 */
final class ObjVec extends Vec
{

}

/**
 * @template-covariant T of int
 * @phpstan-consistent-templates
 */
interface IntColl
{

}

/**
 * @template-covariant T of int
 * @implements IntColl<T>
 */
final class IntCollImpl implements IntColl
{

}

/**
 * @template K
 * @template V
 * @phpstan-consistent-templates
 */
interface Pair
{

}

/**
 * @template K
 * @template V
 * @implements Pair<V, K>
 */
final class Flipped implements Pair
{

}

/** @template T */
interface NotConsistent
{

}

/** @implements NotConsistent<int> */
final class IntNotConsistent implements NotConsistent
{

}

/**
 * @template T
 * @psalm-consistent-templates
 */
interface PsalmColl
{

}

/** @implements PsalmColl<int> */
final class PsalmIntVec implements PsalmColl
{

}

/**
 * @template-covariant T
 * @extends Coll<T>
 */
interface Sequence extends Coll
{

}

/**
 * @extends Coll<int>
 */
interface IntSequence extends Coll
{

}

/**
 * @template-covariant T
 */
final class NoTag implements Sequence
{

}
