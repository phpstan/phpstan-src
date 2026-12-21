<?php

namespace ResultCacheE2EStubEdit;

class UseBuiltInClass
{

	public function run(\Collator $collator): string
	{
		return $collator->getStrength();
	}

}
