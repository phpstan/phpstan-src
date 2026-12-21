<?php
namespace CoverageGapB1AccessoryLooseCompare;

use function PHPStan\Testing\assertType;

/**
 * @param non-empty-string $nonEmpty
 * @param non-empty-list<int> $list
 * @param array<mixed> $array
 */
function f(string $nonEmpty, array $list, array $array): void
{
	assertType('false', $nonEmpty == null);
	assertType('bool', $list == $array);
}
