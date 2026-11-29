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
