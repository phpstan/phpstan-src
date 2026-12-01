<?php declare(strict_types = 1);

namespace RecursiveTypeSharedB;

use function PHPStan\Testing\assertType;

/**
 * @param __recursive<array<string, string|__recursion>> $nested
 */
function offsets(array $nested): void
{
	assertType('__recursive<array<string, __recursion|string>>|string', $nested['a']);
}
