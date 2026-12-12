<?php

namespace ResultCacheE2EReorderedSymbols;

class UsesFirst
{

	public function doFirst(): First
	{
		return new First();
	}

}
