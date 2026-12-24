<?php declare(strict_types = 1);

namespace DefaultValueDependencies;

#[\Attribute]
class WithDefault
{

	public function __construct(int $value = Defaults::VALUE)
	{
	}

}
