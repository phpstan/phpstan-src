<?php

namespace ConditionalGuardOverlappingOtherBranchRule;

use function array_change_key_case;
use function array_filter;
use function array_unique;
use function count;

/** @param array<int> $arr */
function filtered(array $arr, bool $c): void
{
	if ($c) {
		$x = 1;
	} else {
		$arr = array_filter($arr);
	}
	if ($arr === []) {
		return;
	}
	echo $x;
}

/** @param array<int> $arr */
function unsetKey(array $arr, bool $c): void
{
	if ($c) {
		$x = 1;
	} else {
		unset($arr['a']);
	}
	if (count($arr) > 0) {
		echo $x;
	}
}

/** @param list<int> $list */
function uniqueValues(array $list, bool $c): void
{
	if ($c) {
		$x = 1;
	} else {
		$list = array_unique($list);
	}
	if ($list !== []) {
		echo $x;
	}
}

/** @param array<string, int> $arr */
function changedKeyCase(array $arr, bool $c): void
{
	if ($c) {
		$x = 1;
	} else {
		$arr = array_change_key_case($arr);
	}
	if ($arr !== []) {
		echo $x;
	}
}

/** @param array<int|string> $arr */
function filteredByType(array $arr, bool $c): void
{
	if ($c) {
		$x = 1;
	} else {
		$arr = array_filter($arr, 'is_int');
	}
	if ($arr === []) {
		return;
	}
	echo $x;
}
