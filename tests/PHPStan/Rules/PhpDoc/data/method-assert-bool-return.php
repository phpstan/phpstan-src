<?php // lint >= 8.0

namespace MethodAssertBoolReturn;

class Foo
{

	/** @phpstan-assert-if-true int $x */
	public function isInt(mixed $x): bool
	{
		return is_int($x);
	}

	/**
	 * @phpstan-assert-if-true int $x
	 * @return true
	 */
	public function alwaysTrue(mixed $x): bool
	{
		return true;
	}

	/**
	 * @phpstan-assert-if-false int $x
	 * @return false
	 */
	public function alwaysFalse(mixed $x): bool
	{
		return false;
	}

	/** @phpstan-assert-if-true int $x */
	public function untyped(mixed $x)
	{
		return is_int($x);
	}

	/** @phpstan-assert-if-true int $x */
	public function returnsString(mixed $x): string
	{
		return '';
	}

	/** @phpstan-assert-if-false int $x */
	public function returnsVoid(mixed $x): void
	{
	}

	/** @phpstan-assert-if-true int $x */
	public function returnsNullableBool(mixed $x): ?bool
	{
		return null;
	}

	/** @phpstan-assert-if-true int $x */
	public function returnsMixed(mixed $x): mixed
	{
		return null;
	}

	/** @phpstan-assert int $x */
	public function unconditional(mixed $x): void
	{
	}

}
