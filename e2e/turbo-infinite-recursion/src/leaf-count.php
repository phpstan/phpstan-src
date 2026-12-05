<?php declare(strict_types = 1);

namespace TurboInfiniteRecursionE2E;

/**
 * @phpstan-type Node array{value: int, children: list<Node>}
 */
final class LeafCount
{

	/** @param Node $node */
	public function count(array $node): void
	{
		leafCount($node);
	}

}
