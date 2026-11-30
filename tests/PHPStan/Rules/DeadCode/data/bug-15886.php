<?php declare(strict_types = 1);

namespace Bug15886;

/**
 * @param list<string> $forwarded
 */
function byRefConsumedArg(array &$forwarded):void {
	new class($forwarded)
	{
		/**
		 * @var list<string>
		 */
		private array $forwarded;

		/**
		 * @param list<string> $forwarded
		 */
		public function __construct(array &$forwarded)
		{
			$this->forwarded = &$forwarded;
		}

		public function notify(): void
		{
			$this->forwarded[] = 'suite finished';
		}
	};
}

class StaticProperty
{

	/** @var list<string> */
	private static array $log = [];

	/** @param list<string> $log */
	public static function bind(array &$log): void
	{
		self::$log = &$log;
	}

	public static function notify(): void
	{
		self::$log[] = 'x';
	}

}

class OnlyWritten
{

	/** @var list<string> */
	private array $log = [];

	public function notify(): void
	{
		$this->log[] = 'x';
	}

}
