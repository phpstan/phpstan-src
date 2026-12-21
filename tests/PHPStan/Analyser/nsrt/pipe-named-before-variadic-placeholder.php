<?php // lint >= 8.6
namespace CoverageGapPipeNamedBeforeVariadicPlaceholder;

use function PHPStan\Testing\assertType;

final class A
{
	public function two(int $a, string $b): string
	{
		return $b . $a;
	}
}

function add(int $a, int $b): int
{
	return $a + $b;
}

function f(A $o): void
{
	$r = 'z' |> $o->two(a: 1, ...);
	assertType('string', $r);

	$s = 5 |> add(b: 2, ...);
	assertType('int', $s);
}
