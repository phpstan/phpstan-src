<?php declare(strict_types = 1);

namespace ResultCacheE2EFunctionImportType;

function useMethod(Repository $repository): int
{
	return $repository->getId(1);
}
