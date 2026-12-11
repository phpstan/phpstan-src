<?php // lint >= 8.0

namespace UnnecessaryTernaryCalls;

class Foo
{

	/**
	 * @phpstan-pure
	 * @return null
	 */
	public function pureNull()
	{
		return null;
	}

	/**
	 * @phpstan-pure
	 * @return null
	 */
	public static function staticPureNull()
	{
		return null;
	}

	/** @return null */
	public function maybeImpureNull()
	{
		return null;
	}

	/**
	 * @phpstan-pure
	 * @return ($s is string ? int<1, max> : 0)
	 */
	public function size(string $s): int
	{
		return strlen($s) + 1;
	}

	public function pureMethod(?Foo $foo): ?Foo
	{
		return $foo ?: $this->pureNull();
	}

	public function pureStaticMethod(?Foo $foo): ?Foo
	{
		return $foo ?: self::staticPureNull();
	}

	public function maybeImpureMethod(?Foo $foo): ?Foo
	{
		return $foo ?: $this->maybeImpureNull();
	}

	public function nullableReceiver(?Foo $foo, ?Foo $other): ?Foo
	{
		return $foo ?: $other->pureNull();
	}

	public function sizeOfFalse(string|false $s): int
	{
		return $s === false ? 0 : $this->size($s);
	}

	public static function staticSizeOfFalse(string|false $s): int
	{
		return $s === false ? 0 : self::staticSize($s);
	}

	/**
	 * @phpstan-pure
	 * @return ($s is string ? int<1, max> : 0)
	 */
	public static function staticSize(string $s): int
	{
		return strlen($s) + 1;
	}

}

/**
 * @param pure-callable(): null $cb
 */
function pureCallable(?Foo $foo, callable $cb): ?Foo
{
	return $foo ?: $cb();
}

/**
 * @param callable(): null $cb
 */
function impureCallable(?Foo $foo, callable $cb): ?Foo
{
	return $foo ?: $cb();
}

/**
 * @param (pure-callable(): null)|null $cb
 */
function nullableCallable(?Foo $foo, $cb): ?Foo
{
	return $foo ?: $cb();
}

function assignInElse(?Foo $foo, ?Foo $bar): ?Foo
{
	return $foo ?: ($bar = null);
}

function assignInElseOfFullTernary(?int $i, ?int $j): ?int
{
	return $i !== null ? $i : ($j = null);
}

function assignInCondition(?int $i): ?int
{
	return ($j = $i) !== null ? $j : null;
}

function castOfFalse(string|false $value): int
{
	// a cast is not tracked in the scope of the other branch
	return $value === false ? 0 : (int) $value;
}

class OldName
{

	public const ATTR = 1;

}

class NewName
{

	public const ATTR = 1;

}

const OLD_ATTR = 1;

const NEW_ATTR = 1;

function classConstantInMovedBranch(bool $new): int
{
	// NewName may not exist where OldName is used, for example before a PHP version
	return $new ? NewName::ATTR : OldName::ATTR;
}

function constantInMovedBranch(bool $new): int
{
	return $new ? NEW_ATTR : OLD_ATTR;
}

class UntypedReceiver
{

	/** @param Foo $other */
	public function call(bool $b, $other): bool
	{
		// natively, $other can be null, and the call throws an Error
		return $b ?: ($other->pureNull() && false);
	}

}
