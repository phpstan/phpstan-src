<?php declare(strict_types = 1);

namespace RecursiveTypeSharedA;

use function PHPStan\Testing\assertType;

/**
 * @param __recursive<array<string, string|__recursion>> $tree
 */
function recursiveTypeInLoop(array $tree, int $n): void
{
	$x = 'leaf';
	for ($i = 0; $i < $n; $i++) {
		$x = ['value' => $x, 'tree' => $tree];
	}
	assertType("'leaf'|array{value: 'leaf'|__recursive<array{value: 'leaf'|__recursion, tree: __recursive<array<string, __recursion|string>>}>, tree: __recursive<array<string, __recursion|string>>}", $x);
}
