<?php declare(strict_types = 1);

namespace MergeWidenedConditions;

use function PHPStan\Testing\assertType;

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 */
function oneBranchKnowsTheCondition(string $fnName, bool $b): void
{
	$y = null;
	if ($b) {
		$y = $fnName === 'mb_convert_case' ? 1 : 'a';
	}

	assertType("1|'a'|null", $y);
	if ($fnName === 'mb_convert_case') {
		assertType('1|null', $y);
	} else {
		assertType("'a'|null", $y);
	}
}

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 * @param list<string> $strings
 */
function loopBodyKnowsTheCondition(string $fnName, array $strings): void
{
	$y = null;
	foreach ($strings as $s) {
		$y = $fnName === 'mb_convert_case' ? 1 : 'a';
	}

	if ($fnName === 'mb_convert_case') {
		assertType('1|null', $y);
	}
}

/**
 * @param 'strtolower'|'mb_convert_case'|'ucwords' $fnName
 * @param list<int> $intModes
 * @param list<string> $stringModes
 */
function emptyListsOfDifferentValuesOverlap(string $fnName, array $intModes, array $stringModes): void
{
	$modes = [];
	if ($fnName === 'mb_convert_case') {
		$modes = $intModes;
	} elseif ($fnName === 'ucwords') {
		$modes = $stringModes;
	}

	$x = null;
	foreach ($modes as $mode) {
		$x = [$mode];
	}

	if ($fnName === 'mb_convert_case') {
		assertType('array{int}|null', $x);
	}
}

/**
 * @param 'strtolower'|'mb_convert_case' $fnName
 */
function branchStateWiderThanTheCondition(string $fnName, bool $b, bool $c): void
{
	$y = null;
	if ($b) {
		$y = $fnName === 'mb_convert_case' ? 1 : ($c ? 'a' : null);
	}

	if ($fnName === 'mb_convert_case') {
		assertType('1|null', $y);
	}
}
