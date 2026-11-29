<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15886Promoted;

/**
 * @param list<string> $forwarded
 */
function byRefConsumedArg(array &$forwarded):void {
	new class($forwarded)
	{
		/**
		 * @param list<string> $forwarded
		 */
		public function __construct(private array &$forwarded)
		{
		}

		public function notify(): void
		{
			$this->forwarded[] = 'suite finished';
		}
	};
}

class Foo
{

	/**
	 * @param list<string> $forwarded
	 */
	public function __construct(private array &$forwarded)
	{
	}

	public function notify(): void
	{
		$this->forwarded[] = 'suite finished';
	}

}
