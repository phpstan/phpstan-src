<?php // lint >= 8.6

namespace PipeOperatorNarrowing;

use function PHPStan\Testing\assertType;

class Checker
{

	/** @phpstan-assert-if-true non-empty-string $s */
	public function isNonEmpty(string $s): bool
	{
		return $s !== '';
	}

	/** @phpstan-assert-if-true positive-int $i */
	public static function isPositive(int $i): bool
	{
		return $i > 0;
	}

}

/**
 * @param array{key: int|string} $array
 */
function doFoo(mixed $a, mixed $b, mixed $c, mixed $d, array $array, string $s, int $i, Checker $checker): void
{
	if ($a |> is_int(...)) {
		assertType('int', $a);
	} else {
		assertType('mixed~int', $a);
	}

	if ($b |> is_string(?)) {
		assertType('string', $b);
	} else {
		assertType('mixed~string', $b);
	}

	if ($c |> in_array(?, ['a', 'b'], true)) {
		assertType("'a'|'b'", $c);
	}

	if ($array['key'] |> is_string(...)) {
		assertType('string', $array['key']);
	} else {
		assertType('int', $array['key']);
	}

	if ($s |> $checker->isNonEmpty(...)) {
		assertType('non-empty-string', $s);
	}

	if ($i |> Checker::isPositive(...)) {
		assertType('int<1, max>', $i);
	} else {
		assertType('int<min, 0>', $i);
	}

	if (!($d |> is_null(...))) {
		assertType('mixed~null', $d);
	}
}
