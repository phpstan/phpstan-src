<?php declare(strict_types = 1);

namespace Bug16011;

use function PHPStan\Testing\assertType;
use function preg_match;

function twoOptionalGroups(string $name): void
{
	if (preg_match('/^p([a-z]+)?(x)?$/', $name, $m)) {
		if (!isset($m[1])) {
			$m[1] = false;
		}

		assertType("array{0: non-falsy-string, 2?: 'x', 1: string|false}", $m);
	}
}

function threeOptionalGroups(string $name): void
{
	if (preg_match('/^p([a-z]+)?([0-9]+)?(x)?$/', $name, $m)) {
		if (!isset($m[1])) {
			$m[1] = false;
		}

		assertType("array{0: non-falsy-string, 2?: ''|numeric-string, 3?: 'x', 1: string|false}", $m);
	}
}
