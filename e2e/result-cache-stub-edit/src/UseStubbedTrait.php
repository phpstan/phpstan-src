<?php

namespace ResultCacheE2EStubEdit;

class UseStubbedTrait
{

	public function run(UsesStubbedTrait $subject): bool
	{
		return $subject->get();
	}

}
