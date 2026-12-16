<?php

namespace Bug16057;

use function PHPStan\Testing\assertType;

/** @param list<int> $values */
function takesList(array $values): void
{
}

/** @param list<int> $values */
function doFoo(array $values): void
{
	$replace = static function ($value) use (&$replace) {
		if (is_array($value)) {
			return array_map($replace, $value);
		}

		return is_string($value) ? 'a' : $value;
	};

	assertType('static-Closure(mixed): mixed', $replace);
	assertType('mixed', $replace($values));
	takesList($replace($values));
}

/** @param list<int> $values */
function doBar(array $values, mixed $m): void
{
	$replace = static fn ($value) => is_string($value) ? 'a' : $value;

	assertType('mixed', $replace($m));
	assertType('mixed', $replace($values));
	takesList($replace($values));
}
