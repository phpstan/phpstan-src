<?php declare(strict_types = 1);

namespace VariableAllowedUndefinedAfterOffset;

function branches(bool $flag): void
{
	if ($flag) {
		$array = ['a' => 'b'];
	}

	echo $array[$flag ? 'a' : 'b'] ?? 'none';
	echo isset($array[$flag ? 'a' : 'b']) ? 1 : 0;
	echo $array[$flag ? 'a' : 'b'];
}

function byReference(bool $flag): void
{
	preg_match('~a~', 'a', $matches[$flag ? 'a' : 'b']);
}
