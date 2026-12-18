<?php

namespace ResultCacheE2EStubEdit;

class UseStubbedInterface
{

	public function run(ImplementsStubbedInterface $subject): bool
	{
		return $subject->get();
	}

}
