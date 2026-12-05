<?php declare(strict_types = 1);

namespace TurboInfiniteRecursionE2E;

/**
 * @phpstan-type Tree array<string, Tree>
 */
final class ArrayDepth
{

	/** @param Tree $tree */
	public function measure(array $tree): void
	{
		arrayDepth($tree);
	}

}
