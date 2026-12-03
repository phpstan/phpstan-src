<?php declare(strict_types = 1);

namespace ResultCacheE2EFunctionImportType;

/**
 * @phpstan-import-type Id from Aliases
 * @return Id
 */
function getId(mixed $value)
{
	/** @var Id $value */
	return $value;
}
