<?php declare(strict_types = 1);

namespace Bug15886Static;

class Foo
{

	/**
	 * @var list<string>
	 */
	private static array $forwarded = [];

	/**
	 * @param list<string> $forwarded
	 */
	public static function init(array &$forwarded): void
	{
		self::$forwarded = &$forwarded;
	}

	public static function notify(): void
	{
		self::$forwarded[] = 'suite finished';
	}

}

class Bar
{

	/**
	 * @var list<string>
	 */
	private static array $forwarded = [];

	/**
	 * @param list<string> $forwarded
	 */
	public static function init(array &$forwarded): void
	{
		static::$forwarded = &$forwarded;
	}

	public static function notify(): void
	{
		static::$forwarded[] = 'suite finished';
	}

}
