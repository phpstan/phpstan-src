<?php // lint >= 8.1

declare(strict_types = 1);

namespace FirstClassCallableClosureArgument;

use function PHPStan\Testing\assertType;

function byRefUse(): void
{
	$x = 1;
	$f = array_map(...);
	$f(function (int $v) use (&$x): int {
		$x = 'z';

		return $v;
	}, [1]);
	assertType("1|'z'", $x);
}

function byRefUseNamedArguments(): void
{
	$x = 1;
	$f = array_map(...);
	$f(array: [1], callback: function (int $v) use (&$x): int {
		$x = 'z';

		return $v;
	});
	assertType("1|'z'", $x);
}

function byRefUseOfUndefinedVariable(): void
{
	$f = array_map(...);
	$f(function (int $v) use (&$x): int {
		$x = 'z';

		return $v;
	}, [1]);
	assertType("'z'|null", $x);
}

function byRefUseAndByRefParameter(): void
{
	$x = 1;
	$list = [2, 1];
	$f = usort(...);
	$f($list, function (int $a, int $b) use (&$x): int {
		$x = 'z';

		return $a <=> $b;
	});
	assertType("1|'z'", $x);
	assertType('non-empty-list<1|2>', $list);
}

class Bound
{

	public ?int $property = null;

}

class Foo
{

	public ?int $property = null;

	/** @phpstan-impure */
	public function change(): int
	{
		$this->property = 5;

		return 1;
	}

	/**
	 * @param callable(): int $c
	 */
	public function call(callable $c): int
	{
		return $c();
	}

	/**
	 * @param callable(): int $c
	 */
	public static function staticCall(callable $c): int
	{
		return $c();
	}

	/**
	 * @param callable(): int $c
	 * @param-later-invoked-callable $c
	 * @phpstan-pure
	 */
	public function callLater(callable $c): int
	{
		return 1;
	}

	/**
	 * @param \Closure(): int $c
	 * @param-closure-this Bound $c
	 * @phpstan-pure
	 */
	public function callBound(\Closure $c): int
	{
		return 1;
	}

	public function byRefUseInMethodCallable(): void
	{
		$x = 1;
		$f = $this->call(...);
		$f(function () use (&$x): int {
			$x = 'z';

			return 1;
		});
		assertType("1|'z'", $x);
	}

	public function byRefUseInStaticMethodCallable(): void
	{
		$x = 1;
		$f = self::staticCall(...);
		$f(function () use (&$x): int {
			$x = 'z';

			return 1;
		});
		assertType("1|'z'", $x);
	}

	public function byRefUseInUnionOfCallables(bool $b): void
	{
		$x = 1;
		$f = $b ? $this->call(...) : self::staticCall(...);
		$f(function () use (&$x): int {
			$x = 'z';

			return 1;
		});
		assertType("1|'z'", $x);
	}

	public function closureWritesProperty(): void
	{
		$this->property = null;
		$f = array_map(...);
		$f(function (int $v): int {
			$this->property = 5;

			return $v;
		}, [1]);
		assertType('int|null', $this->property);
	}

	public function arrowFunctionWritesProperty(): void
	{
		$this->property = null;
		$f = array_map(...);
		$f(fn (int $v): int => $this->change(), [1]);
		assertType('int|null', $this->property);
	}

	public function closureInvokedLaterWritesProperty(): void
	{
		$this->property = null;
		$f = $this->callLater(...);
		$r = $f(function (): int {
			$this->property = 5;

			return 1;
		});
		assertType('null', $this->property);
	}

	public function closureWritesPropertyOfBoundThis(): void
	{
		$this->property = null;
		$r = $this->callBound(function (): int {
			$this->property = 5;

			return 1;
		});
		assertType('null', $this->property);

		$f = $this->callBound(...);
		$r = $f(function (): int {
			$this->property = 5;

			return 1;
		});
		assertType('null', $this->property);
	}

}
