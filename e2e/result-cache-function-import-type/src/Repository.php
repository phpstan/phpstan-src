<?php declare(strict_types = 1);

namespace ResultCacheE2EFunctionImportType;

final class Repository
{

	/**
	 * @phpstan-import-type Id from Aliases
	 * @return Id
	 */
	public function getId(mixed $value)
	{
		/** @var Id $value */
		return $value;
	}

}
