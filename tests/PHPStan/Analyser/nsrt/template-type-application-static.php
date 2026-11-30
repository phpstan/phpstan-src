<?php declare(strict_types = 1);

namespace TemplateTypeApplicationStatic;

use function PHPStan\Testing\assertType;

/**
 * @template-covariant T
 * @phpstan-consistent-templates
 */
interface Coll
{

	/**
	 * @template U
	 * @param callable(T): U $f
	 * @return static<U>
	 */
	public function map(callable $f);

	/** @return static */
	public function filter();

}

/**
 * @template-covariant T
 * @implements Coll<T>
 */
final class Vec implements Coll
{

	/** @var static<string> */
	public $strings;

	public function map(callable $f)
	{
		throw new \Exception();
	}

	public function filter()
	{
		return $this;
	}

}

/** @template-covariant T */
interface Loose
{

	/**
	 * @template U
	 * @param callable(T): U $f
	 * @return static<U>
	 */
	public function map(callable $f);

}

/**
 * @template TColl of Coll
 * @param TColl<int> $c
 * @return TColl<string>
 */
function stringify(Coll $c): Coll
{
	assertType('TColl<decimal-int-string>', $c->map(static fn (int $i): string => (string) $i));
	assertType('TColl<int>', $c->filter());

	return $c->map(static fn (int $i): string => (string) $i);
}

/**
 * @template TColl of Coll<int>
 * @param TColl $c
 * @return TColl
 */
function plain(Coll $c): Coll
{
	assertType('TColl<decimal-int-string>', $c->map(static fn (int $i): string => (string) $i));
	assertType('TColl of TemplateTypeApplicationStatic\Coll<int> (function TemplateTypeApplicationStatic\plain(), argument)', $c->filter());

	return $c->filter();
}

/**
 * @template TVec of Vec
 * @param TVec<int> $vec
 */
function property(Vec $vec): void
{
	assertType('TVec<string>', $vec->strings);
}

/**
 * @template TLoose of Loose<int>
 * @param TLoose $c
 */
function loose(Loose $c): void
{
	// without @phpstan-consistent-templates the class is not known to hold strings
	assertType('TemplateTypeApplicationStatic\Loose<decimal-int-string>', $c->map(static fn (int $i): string => (string) $i));
}

/**
 * @param Vec<int> $vec
 */
function test(Vec $vec): void
{
	assertType('TemplateTypeApplicationStatic\Vec<string>', stringify($vec));
	assertType('TemplateTypeApplicationStatic\Vec<int>', plain($vec));
	assertType('TemplateTypeApplicationStatic\Vec<decimal-int-string>', $vec->map(static fn (int $i): string => (string) $i));
}
