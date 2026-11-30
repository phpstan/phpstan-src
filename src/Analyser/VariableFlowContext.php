<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Type\Type;

/** Live variables at the surrounding control-flow destinations. */
final class VariableFlowContext
{

	/**
	 * Each live set is grouped like the ones VariableLivenessResolver::liveBefore() passes around.
	 *
	 * @param array<string, array<string, true>> $return
	 * @param list<array<string, array<string, true>>> $breaks
	 * @param list<array<string, array<string, true>>> $continues
	 * @param list<array{Type, array<string, array<string, true>>}> $catches
	 * @param array<string, array<string, true>> $uncaught
	 */
	public function __construct(
		public readonly array $return,
		public readonly array $breaks = [],
		public readonly array $continues = [],
		public readonly array $catches = [],
		public readonly array $uncaught = [],
	)
	{
	}

}
