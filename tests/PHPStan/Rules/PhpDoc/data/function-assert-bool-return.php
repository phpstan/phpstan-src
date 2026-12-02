<?php // lint >= 8.0

namespace FunctionAssertBoolReturn;

/** @phpstan-assert-if-true int $x */
function isInt(mixed $x): bool
{
	return is_int($x);
}

/** @phpstan-assert-if-true int $x */
function returnsInt(mixed $x): int
{
	return 1;
}
