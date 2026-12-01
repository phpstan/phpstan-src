<?php

namespace FixTooWideReturnTypeFunction;

function nullableNative(): ?string
{
	return 'foo';
}

/**
 * @return string|int|null The value.
 */
function phpDocOnly()
{
	return 'foo';
}

/**
 * @return string|null
 */
function nativeAndPhpDoc(): ?string
{
	return 'foo';
}

/**
 * @return bool
 */
function alwaysTrue(): bool
{
	if (rand(0, 1)) {
		return true;
	}

	return true;
}

/**
 * @return non-empty-string|null
 */
function narrowerPhpDocThanNative(): ?string
{
	return 'foo';
}

/**
 * @return ?string
 */
function nullablePhpDocOnly()
{
	return 'foo';
}

/**
 * @return ?non-empty-string The value.
 */
function nullablePhpDocAndNative(): ?string
{
	return 'foo';
}
