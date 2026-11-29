<?php declare(strict_types = 1);

namespace Bug15886Local;

class ThrowawayLocal
{

	/** @var list<string> */
	private array $cache;

	public function __construct()
	{
		$tmp = [];
		$this->cache = &$tmp;
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class ByValueParameter
{

	/** @var list<string> */
	private array $cache;

	/** @param list<string> $tmp */
	public function __construct(array $tmp)
	{
		$this->cache = &$tmp;
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class LocalReadAfterwards
{

	/** @var list<string> */
	private array $cache;

	public function __construct()
	{
		$tmp = [];
		$this->cache = &$tmp;
		$this->add();
		echo count($tmp);
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class LocalPassedOn
{

	/** @var list<string> */
	private array $cache;

	/** @param \ArrayObject<int, mixed> $registry */
	public function __construct(\ArrayObject $registry)
	{
		$tmp = [];
		$this->cache = &$tmp;
		$registry->append($tmp);
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class GlobalVariable
{

	/** @var list<string> */
	private array $cache;

	public function __construct()
	{
		global $tmp;
		$this->cache = &$tmp;
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class StaticVariable
{

	/** @var list<string> */
	private array $cache;

	public function __construct()
	{
		static $tmp = [];
		$this->cache = &$tmp;
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class CapturedByClosure
{

	/** @var list<string> */
	private array $cache;

	public \Closure $count;

	public function __construct()
	{
		$tmp = [];
		$this->cache = &$tmp;
		$this->count = static function () use (&$tmp): int {
			return count($tmp);
		};
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class Compacted
{

	/** @var list<string> */
	private array $cache;

	/** @return array<string, mixed> */
	public function bind(): array
	{
		$tmp = [];
		$this->cache = &$tmp;

		return compact('tmp');
	}

	public function add(): void
	{
		$this->cache[] = 'x';
	}

}

class StaticPropertyThrowawayLocal
{

	/** @var list<string> */
	private static array $cache = [];

	public static function bind(): void
	{
		$tmp = [];
		self::$cache = &$tmp;
	}

	public static function add(): void
	{
		self::$cache[] = 'x';
	}

}
