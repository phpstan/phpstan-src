<?php

namespace Bug16011;

use function array_key_exists;
use function PHPStan\Testing\assertType;

function twoOptionalGroups(string $name): void
{
	if (preg_match('/^p([a-z]+)?(x)?$/', $name, $m)) {
		if (!isset($m[1])) {
			assertType('array{non-falsy-string}', $m);
			$m[1] = false;
			assertType('array{non-falsy-string, false}', $m);
		}

		assertType("array{non-falsy-string, false}|list{0: non-falsy-string, 1: string, 2?: 'x'}", $m);
	}
}

function threeOptionalGroups(string $name): void
{
	if (preg_match('/^p([a-z]+)?(x)?(y)?$/', $name, $m)) {
		if (!isset($m[1])) {
			assertType('array{non-falsy-string}', $m);
			$m[1] = false;
		}

		assertType("array{non-falsy-string, false}|list{0: non-falsy-string, 1: string, 2?: ''|'x', 3?: 'y'}", $m);
	}
}

function unmatchedAsNull(string $name): void
{
	if (preg_match('/^p([a-z]+)?(x)?$/', $name, $m, PREG_UNMATCHED_AS_NULL)) {
		if (!isset($m[1])) {
			$m[1] = false;
		}

		assertType("array{non-falsy-string, non-empty-string|false, 'x'|null}", $m);
	}
}

function preservesNextAutoIndexAfterUnset(bool $c): void
{
	$a = ['a', 'b'];
	if ($c) {
		unset($a[1]);
	}
	if (!array_key_exists(1, $a)) {
		$a[] = 'c';
		assertType("array{0: 'a', 2: 'c'}", $a);
	}
}

/** @param list{0: string, 2?: int, 1?: string} $a */
function outOfOrderOptionalListAppend(array $a): void
{
	if (!array_key_exists(2, $a)) {
		assertType('list{0: string, 1?: string}', $a);
		$a[] = 'x';
		assertType("list{0: string, 1: string, 3?: 'x'}", $a);
	}
}
