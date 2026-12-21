<?php

namespace ResultCacheE2EStubEdit;

class UsePhpDocOnly
{

	/**
	 * @param Baz $baz
	 */
	public function run($baz): bool
	{
		return $baz->get();
	}

}
