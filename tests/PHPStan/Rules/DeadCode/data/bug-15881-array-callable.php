<?php declare(strict_types = 1);

namespace Bug15881;

class ArrayCallableConstant
{

	const HANDLER = [self::class, 'handle'];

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
