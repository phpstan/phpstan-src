<?php

namespace ResultCacheE2EReorderedSymbols;

class UsesMembers
{

	public function doUse(Members $members): string
	{
		return $members->getFirst();
	}

}
