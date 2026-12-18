<?php

namespace ResultCacheE2EStubEdit;

class UseStubbedMixin
{

	public function run(HasStubbedMixin $subject): bool
	{
		return $subject->fromMixin();
	}

}
