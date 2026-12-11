<?php declare(strict_types = 1);

namespace ForeachValueIterateeConditions;

use function PHPStan\Testing\assertType;

/**
 * @param 'strtolower'|'mb_convert_case'|'ucwords' $fnName
 * @param list<int> $intModes
 * @param list<string> $stringModes
 */
function valueFollowsTheIteratee(string $fnName, array $intModes, array $stringModes): void
{
	$modes = [];
	if ($fnName === 'mb_convert_case') {
		$modes = $intModes;
	} elseif ($fnName === 'ucwords') {
		$modes = $stringModes;
	}

	foreach ($modes as $mode) {
		assertType('int|string', $mode);
		if ($fnName === 'mb_convert_case') {
			assertType('int', $mode);
		} elseif ($fnName === 'ucwords') {
			assertType('string', $mode);
		}
	}
}

/**
 * @param int|string $k
 * @param array<string, int> $ints
 * @param array<string, string> $strings
 */
function conditionOnTheLoopKeyIsStale($k, array $ints, array $strings): void
{
	if (is_int($k)) {
		$items = $ints;
	} else {
		$items = $strings;
	}

	foreach ($items as $k => $item) {
		assertType('string', $k);
		assertType('int|string', $item);
		if (is_string($k)) {
			assertType('int|string', $item);
		}
	}
}

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 * @param list<int> $intModes
 * @param list<string> $stringModes
 */
function iterateeMightNotBeDefined(string $fnName, bool $b, array $intModes, array $stringModes): void
{
	if ($fnName === 'mb_convert_case') {
		$modes = $intModes;
	} else {
		if ($b) {
			$modes = $stringModes;
		}
	}

	foreach ($modes as $mode) {
		if ($fnName === 'strtolower') {
			assertType('string', $mode);
		}
	}
}
