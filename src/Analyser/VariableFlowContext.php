<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Type\Type;

/** Live variables at the surrounding control-flow destinations. */
final class VariableFlowContext
{

	/**
	 * @param array<string, true> $return
	 * @param list<array<string, true>> $breaks
	 * @param list<array<string, true>> $continues
	 * @param list<array{Type|null, array<string, true>}> $catches
	 * @param array<string, true> $uncaught
	 * @param bool $resumesAfterThrow whether code of the function can run after a throw - a catch or a finally
	 */
	public function __construct(
		public readonly array $return,
		public readonly array $breaks = [],
		public readonly array $continues = [],
		public readonly array $catches = [],
		public readonly array $uncaught = [],
		public readonly bool $resumesAfterThrow = false,
	)
	{
	}

}
