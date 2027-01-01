<?php declare(strict_types = 1);

namespace ResultCacheE2ERequireAlias;

function useShared(): int
{
	return Shared::value();
}
