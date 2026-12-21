<?php // lint >= 8.1
namespace CoverageGapCallableOrStringParamGenericName;

use function PHPStan\Testing\assertType;

/**
 * @template A
 * @param A $a
 * @return A
 */
function identity($a)
{
	return $a;
}

/**
 * @template U
 * @param (callable(int): U)|string $f
 * @return list<U>
 */
function apply($f): array
{
	return [];
}

function f(): void
{
	assertType('list<int>', apply(identity(...)));
}
