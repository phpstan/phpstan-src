<?php // lint >= 8.5

declare(strict_types = 1);

namespace Bug15881;

use Closure;

class ConstantFirstClassCallable
{

	const HANDLER = self::handle(...);

	private static function handle(): int
	{
		return 10;
	}

}

class ClosureConstant
{

	const HANDLER = static function (): int {
		return self::handle();
	};

	private static function handle(): int
	{
		return 10;
	}

}

class ArrayCallableConstant
{

	const HANDLER = [self::class, 'handle'];

	private static function handle(): int
	{
		return 10;
	}

}

class ParameterDefaultFirstClassCallable
{

	public function doSomething(Closure $callback = self::handle(...)): void
	{
		$callback();
	}

	private static function handle(): int
	{
		return 10;
	}

}

class ConstantFetchFirstClassCallable
{

	private const DEFAULT_CALLBACK = self::handle(...);

	public function doSomething(Closure $callback = self::DEFAULT_CALLBACK): void
	{
		$callback();
	}

	private static function handle(): int
	{
		return 10;
	}

}

enum EnumConstantFirstClassCallable: int
{

	case Ten = 10;

	const HANDLER = self::handle(...);

	private static function handle(): int
	{
		return 10;
	}

}

class UnusedMethod
{

	private static function handle(): int
	{
		return 10;
	}

}
