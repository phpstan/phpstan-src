<?php declare(strict_types = 1);

namespace Bug16008;

/** @return array<int, string> */
function selfKeyed(string $value): array
{
	$list = [];
	$item = strtoupper($value);
	$list[\count($list) + 1] = $item;

	return $list;
}

/** @return array<int, string> */
function hoistedKey(string $value): array
{
	$list = [];
	$item = strtoupper($value);
	$key = \count($list) + 1;
	$list[$key] = $item;

	return $list;
}
