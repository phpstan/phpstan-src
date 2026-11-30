<?php declare(strict_types = 1);

namespace Bug15886ArrayOffset;

class ArrayOffset
{
	/** @var array<string, int> */
	private array $counters = [];

	public function bind(int &$counter): void
	{
		$this->counters['requests'] = &$counter;
	}

	public function reset(): void
	{
		$this->counters['requests'] = 0;
	}
}

class NestedArrayOffset
{
	/** @var array<string, array<string, int>> */
	private array $counters = [];

	public function bind(int &$counter): void
	{
		$this->counters['http']['requests'] = &$counter;
	}

	public function reset(): void
	{
		$this->counters['http']['requests'] = 0;
	}
}

class StaticArrayOffset
{
	/** @var array<string, int> */
	private static array $counters = [];

	public static function bind(int &$counter): void
	{
		self::$counters['requests'] = &$counter;
	}

	public static function reset(): void
	{
		self::$counters['requests'] = 0;
	}
}

class ArrayOffsetThrowawayLocal
{
	/** @var array<string, int> */
	private array $counters = [];

	public function bind(): void
	{
		$counter = 0;
		$this->counters['requests'] = &$counter;
	}

	public function reset(): void
	{
		$this->counters['requests'] = 0;
	}
}
