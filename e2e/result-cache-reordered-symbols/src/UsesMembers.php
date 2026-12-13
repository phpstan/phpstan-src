<?php

namespace ResultCacheE2EReorderedSymbols;

class UsesMembers
{

	public function doUse(Members $members): string
	{
		return $members->getFirst();
	}

	public function doCast(Members $members): int
	{
		[$first] = array_values((array) $members);

		return $first;
	}

}
