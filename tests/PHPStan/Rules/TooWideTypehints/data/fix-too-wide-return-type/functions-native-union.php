<?php // lint >= 8.0

namespace FixTooWideReturnTypeFunctionNativeUnion;

function nativeUnion(): string|int|null
{
	return 1;
}

function alwaysFalse(): bool|int
{
	if (rand(0, 1)) {
		return 1;
	}

	return false;
}
