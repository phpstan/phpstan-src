<?php declare(strict_types = 1);

namespace TurboInfiniteRecursionE2E;

/**
 * @param array<string, array<string, int>> $nested
 * @param array{value: int, children: list<array{value: int}>} $node
 * @param array<string, array<string, 'a'|'b'>> $strings
 */
function finite(array $nested, array $node, array $strings): void
{
	arrayDepth($nested);
	leafCount($node);
	generalizeStrings($strings);
}
