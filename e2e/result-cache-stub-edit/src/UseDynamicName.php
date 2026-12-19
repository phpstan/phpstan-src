<?php

namespace ResultCacheE2EStubEdit;

class UseDynamicName
{

	public function run(): bool
	{
		$class = 'ResultCacheE2EStubEdit\Baz';
		$method = 'get';

		return (new $class())->$method();
	}

}
