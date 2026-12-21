<?php

namespace DeclareStrictTypesInMethod;

class Foo
{

	public function doFoo(): void
	{
		declare(strict_types=1);
	}

	public function doBar(): int
	{
		declare(strict_types=1);
	}

}
