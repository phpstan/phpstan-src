<?php declare(strict_types = 1);

namespace TemplateTypeApplicationRules;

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
 * @template TColl of Coll
 * @param TColl<string> $c
 * @param Coll<string> $other
 * @param TColl<int> $ints
 * @return TColl<string>
 */
function same(Coll $c, Coll $other, Coll $ints, bool $b): Coll
{
	if ($b) {
		return $other;
	}
	if (rand(0, 1) === 0) {
		return $ints;
	}

	return $c;
}

/**
 * @template TColl of Coll
 * @param TColl<int> $c
 * @return TColl<int>
 */
function ints(Coll $c): Coll
{
	return $c;
}

/**
 * @param Vec<string> $strings
 * @param Vec<int> $ints
 */
function test(Vec $strings, Vec $ints): void
{
	ints($ints);
	ints($strings);
	ints(new \stdClass());
}

/**
 * @template-covariant T
 * @phpstan-consistent-templates
 */
interface Mappable
{

	/**
	 * @template U
	 * @param callable(T): U $f
	 * @return static<U>
	 */
	public function map(callable $f);

}

/**
 * @template TMappable of Mappable
 * @param TMappable<int> $m
 * @return TMappable<string>
 */
function mapped(Mappable $m): Mappable
{
	return $m->map(static fn (int $i): string => (string) $i);
}

/**
 * @template TMappable of Mappable
 * @param TMappable<int> $m
 * @return TMappable<int>
 */
function mappedWrongly(Mappable $m): Mappable
{
	return $m->map(static fn (int $i): string => (string) $i);
}

/**
 * @template T
 * @phpstan-consistent-templates
 */
interface InvariantMappable
{

	/**
	 * @template U
	 * @param callable(T): U $f
	 * @return static<U>
	 */
	public function map(callable $f);

}

/**
 * @template TMappable of InvariantMappable
 * @param TMappable<int> $m
 * @return TMappable<string>
 */
function mappedInvariant(InvariantMappable $m): InvariantMappable
{
	return $m->map(static fn (int $i): string => (string) $i);
}
