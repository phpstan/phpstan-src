<?php

namespace FixMissingReturnTypeIgnores;

/**
 * Returns the list.
 *
 * @param list<int> $a
 * @phpstan-ignore missingType.parameter
 */
function ignoreByIdentifier(array $a, $b)
{
	return $a;
}

/**
 * @param list<int> $a
 * @phpstan-ignore-next-line
 */
function ignoreNextLine(array $a, $b)
{
	return $a;
}

/**
 * @phpstan-ignore missingType.parameter
 * @param list<int> $a
 */
function ignoreAboveParam(array $a, $b)
{
	return $a;
}

/**
 * @phpstan-ignore missingType.parameter
 */
function ignoreOnly(int $i, $b)
{
	return ['a' => $i];
}
