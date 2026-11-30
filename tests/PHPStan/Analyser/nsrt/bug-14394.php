<?php declare(strict_types = 1);

namespace Bug14394;

use function PHPStan\Testing\assertType;

class Cl {
	/**
	 * @param list<mixed> $v2
	 * @param list<float> $floats
	 * @param array<string, float> $map
	 * @param array<array<float>> $nested
	 * @param array{a?: float} $optional
	 * @param mixed $m
	 */
	public static function test(float $v1, array $v2, array $floats, array $map, array $nested, array $optional, int $i, $m): void {
		assertType('false', $v1 == NAN);
		assertType('false', $v1 === NAN);
		assertType('bool', $v2 == [NAN]); // [true] == [NAN]
		assertType('false', $v2 === [NAN]);

		assertType('true', $v1 != NAN);
		assertType('true', $v1 !== NAN);
		assertType('bool', $v2 != [NAN]);
		assertType('true', $v2 !== [NAN]);

		assertType('false', NAN === $v1);
		assertType('false', [NAN] === $v2);
		assertType('false', $floats == [NAN]);
		assertType('false', [1.0, NAN] == $floats);
		assertType('false', $floats === [1.0, NAN]);
		assertType('false', $map == ['a' => NAN]);
		assertType('false', $nested === [[NAN]]);
		assertType('false', $nested == [[NAN]]);
		assertType('bool', $nested === [[1.0]]);
		assertType('bool', $optional === ['a' => 1.0]);
		assertType('false', $m === NAN);
		assertType('bool', $m == NAN);

		assertType('2', match ($v1) { NAN => 1, default => 2 });
		assertType('2', match ($v2) { [NAN] => 1, default => 2 });

		$n = NAN;
		assertType('false', $n === $n);
		assertType('false', $n == $n);
		assertType('true', $n !== $n);
		assertType('true', $n != $n);
		assertType('bool', $v1 === $v1);
		assertType('bool', $v1 == $v1);
		assertType('bool', $m === $m);
		assertType('true', $i === $i);
		assertType('true', $i == $i);
		assertType('true', $v2 === $v2);
		assertType('true', $v2 == $v2);
	}
}

/**
 * @param list<float> $floats
 * @param array{NAN}|array{1.0, NAN} $nanArrays
 * @param array{NAN}|array{1.0} $someNanArrays
 */
function unionOfConstantArrays(array $floats, array $nanArrays, array $someNanArrays): void
{
	assertType('false', $floats === $nanArrays);
	assertType('false', $nanArrays == $floats);
	assertType('bool', $floats === $someNanArrays);
}
