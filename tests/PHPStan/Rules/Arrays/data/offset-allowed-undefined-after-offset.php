<?php declare(strict_types = 1);

namespace OffsetAllowedUndefinedAfterOffset;

/** @param array{a?: array<string, string>} $array */
function branches(array $array, bool $flag): void
{
	echo $array['a'][$flag ? 'a' : 'b'] ?? 'none';
	echo isset($array['a'][$flag ? 'a' : 'b']) ? 1 : 0;
	echo empty($array['a'][$flag ? 'a' : 'b']) ? 1 : 0;
	unset($array['a'][$flag ? 'a' : 'b']);
}

/** @param array{a?: array<string, string>} $array */
function notAllowed(array $array, bool $flag): void
{
	echo $array['a'][$flag ? 'a' : 'b'];
}
