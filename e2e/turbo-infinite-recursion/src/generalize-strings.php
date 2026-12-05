<?php declare(strict_types = 1);

namespace TurboInfiniteRecursionE2E;

/**
 * @phpstan-type Selection array<string, 'yes'|Selection>
 */
final class GeneralizeStrings
{

	/** @param Selection $selection */
	public function generalize(array $selection): void
	{
		generalizeStrings($selection);
	}

}
