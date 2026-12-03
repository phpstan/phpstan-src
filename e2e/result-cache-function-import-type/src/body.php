<?php declare(strict_types = 1);

namespace ResultCacheE2EFunctionImportType;

/**
 * @phpstan-import-type Id from Aliases
 */
function idInBody(mixed $value): int
{
	/** @var Id $value */
	return $value;
}
