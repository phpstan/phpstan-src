<?php // lint >= 8.0
namespace CoverageGapStaticCallUnionClassAsserts;

use function PHPStan\Testing\assertType;

class Other
{
	public static function isString(mixed $x): bool
	{
		return true;
	}

	/** @phpstan-assert-if-true int $x */
	public static function isInt(mixed $x): bool
	{
		return is_int($x);
	}
}

class Other2
{
	public static function isInt(mixed $x): bool
	{
		return true;
	}
}

class Caller
{
	/** @phpstan-assert-if-true string $x */
	public static function isString(mixed $x): bool
	{
		return is_string($x);
	}

	public function test(bool $flag, mixed $x): void
	{
		$class = $flag ? self::class : Other::class;
		if ($class::isString($x)) {
			assertType('mixed', $x);
		}
		$static = $flag ? Other2::class : Other::class;
		if ($static::isInt($x)) {
			assertType('mixed', $x);
		}
	}
}
