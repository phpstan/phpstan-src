<?php // lint >= 8.6
namespace CoverageGapB1PartialApplicationBound;

use function PHPStan\Testing\assertType;

class Pen {}

/**
 * @template T
 * @param T $value
 * @return array{T, T}
 */
function twice(mixed $value, int $count = 2): array
{
	return [$value, $value];
}

function sum(int $a, int $b = 0, float ...$rest): float
{
	return $a + $b + array_sum($rest);
}

function f(Pen $pen): void
{
	assertType('static-Closure(int=): array{CoverageGapB1PartialApplicationBound\Pen, CoverageGapB1PartialApplicationBound\Pen}', twice($pen, ...));
	assertType('static-Closure(float ...): float', sum(1, 2, 3.5, ...));
}
