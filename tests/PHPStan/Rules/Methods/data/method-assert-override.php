<?php // lint >= 8.0

namespace MethodAssertOverride;

class Foo
{

	/** @phpstan-assert-if-true int $x */
	public function isInt(mixed $x): bool
	{
		return is_int($x);
	}

	/** @phpstan-assert int $x */
	public function assertInt(mixed $x): void
	{
	}

	/**
	 * @phpstan-assert-if-true int $x
	 * @phpstan-assert-if-true string $y
	 */
	public function both(mixed $x, mixed $y): bool
	{
		return is_int($x) && is_string($y);
	}

	/** @phpstan-assert-if-true =int $x */
	public function isIntOneSided(mixed $x): bool
	{
		return is_int($x);
	}

	/** @phpstan-assert-if-true int $x */
	public function isIntOnUnion(int|string $x): bool
	{
		return is_int($x);
	}

}

class Inherits extends Foo
{

	public function isInt(mixed $x): bool
	{
		return false;
	}

	public function assertInt(mixed $x): void
	{
	}

}

class SameTags extends Foo
{

	/** @phpstan-assert-if-true int $renamed */
	public function isInt(mixed $renamed): bool
	{
		return is_int($renamed);
	}

	/** @phpstan-assert positive-int $x */
	public function assertInt(mixed $x): void
	{
	}

	/**
	 * @phpstan-assert-if-true int $x
	 * @phpstan-assert-if-true string $y
	 * @phpstan-assert-if-true string $z
	 */
	public function both(mixed $x, mixed $y, mixed $z = null): bool
	{
		return is_int($x) && is_string($y);
	}

	/** @phpstan-assert-if-true =positive-int $x */
	public function isIntOneSided(mixed $x): bool
	{
		return is_int($x);
	}

	/** @phpstan-assert-if-false string $x */
	public function isIntOnUnion(int|string $x): bool
	{
		return is_int($x);
	}

}

class Narrower extends Foo
{

	/** @phpstan-assert-if-true positive-int $x */
	public function isInt(mixed $x): bool
	{
		return is_int($x) && $x > 0;
	}

	/** @phpstan-assert string $x */
	public function assertInt(mixed $x): void
	{
	}

	/** @phpstan-assert-if-true int $x */
	public function both(mixed $x, mixed $y): bool
	{
		return is_int($x);
	}

	/** @phpstan-assert-if-true =int|string $x */
	public function isIntOneSided(mixed $x): bool
	{
		return is_int($x) || is_string($x);
	}

}

class AlwaysTrue extends Foo
{

	/**
	 * @phpstan-assert-if-true positive-int $x
	 * @return true
	 */
	public function isInt(mixed $x): bool
	{
		return true;
	}

}

/** @template T */
abstract class GenericChecker
{

	/** @phpstan-assert-if-true T $x */
	abstract public function check(mixed $x): bool;

}

/** @extends GenericChecker<int> */
class IntChecker extends GenericChecker
{

	/** @phpstan-assert-if-true int $x */
	public function check(mixed $x): bool
	{
		return is_int($x);
	}

}

/** @extends GenericChecker<int> */
class StringChecker extends GenericChecker
{

	/** @phpstan-assert-if-true string $x */
	public function check(mixed $x): bool
	{
		return is_string($x);
	}

}

class Renamed extends Foo
{

	/**
	 * @no-named-arguments
	 * @phpstan-assert-if-true int $value
	 */
	public function isInt(mixed $value): bool
	{
		return is_int($value);
	}

	/** @phpstan-assert string $value */
	public function assertInt(mixed $value): void
	{
	}

	/**
	 * @phpstan-assert-if-true int $y
	 * @phpstan-assert-if-true string $x
	 */
	public function both(mixed $y, mixed $x): bool
	{
		return is_int($y) && is_string($x);
	}

}
