<?php declare(strict_types = 1);

namespace OffsetWriteDerivedConditions;

use function PHPStan\Testing\assertType;

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 */
function appendedValue(string $fnName, string $s, int $i, string $t): void
{
	$mode = $fnName === 'mb_convert_case' ? $i : $t;
	$parameters = [];
	$parameters[] = [$s, $mode];

	assertType('array{array{string, int|string}}', $parameters);
	if ($fnName === 'mb_convert_case') {
		assertType('array{array{string, int}}', $parameters);
	} else {
		assertType('array{array{string, string}}', $parameters);
	}
}

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 */
function writtenKey(string $fnName): void
{
	$key = $fnName === 'mb_convert_case' ? 'mode' : 'separators';
	$options = [];
	$options[$key] = true;

	if ($fnName === 'mb_convert_case') {
		assertType('array{mode: true}', $options);
	}
}

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 */
function secondWriteKeepsTheFirst(string $fnName, string $s, int $i, string $t): void
{
	$mode = $fnName === 'mb_convert_case' ? $i : $t;
	$parameters = [];
	$parameters[] = [$s, $mode];
	$parameters[] = [$s, $mode];

	if ($fnName === 'mb_convert_case') {
		assertType('array{array{string, int}, array{string, int}}', $parameters);
	}
}

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 */
function guardOnTheWrittenArrayIsStale(string $fnName, int $i): void
{
	$parameters = $fnName === 'mb_convert_case' ? [1] : ['a'];
	$parameters[0] = $i;

	assertType('array{int}', $parameters);
	if ($fnName === 'mb_convert_case') {
		assertType('array{int}', $parameters);
	}
}

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 */
function writeToMaybeDefinedArray(string $fnName, string $s, bool $b): void
{
	$mode = $fnName === 'mb_convert_case' ? 1 : 'x';
	if ($b) {
		$parameters = ['a'];
	}
	$parameters[] = [$s, $mode];

	if ($fnName === 'mb_convert_case') {
		assertType("array{'a', array{string, 1}}", $parameters);
	}
}

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 */
function writeReadsMaybeDefinedVariable(string $fnName, string $s, bool $b): void
{
	if ($fnName === 'mb_convert_case') {
		if ($b) {
			$mode = 1;
		}
	} else {
		$mode = 'x';
	}
	$parameters = [];
	$parameters[] = [$s, $mode ?? 0];

	if ($fnName === 'mb_convert_case') {
		assertType('array{array{string, 0|1}}', $parameters);
	}
}
