<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15886Uninitialized;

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

class Promoted
{

	/** @param list<string> $f */
	public function __construct(private array &$f)
	{
		$this->f[] = 'a';
	}

}
