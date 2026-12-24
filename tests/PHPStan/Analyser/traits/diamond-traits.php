<?php

namespace DiamondTraits;

trait Foo
{

	public function doFoo(): int
	{
		return 'foo';
	}

}

trait Bar
{

	public function doBar(): int
	{
		return 'bar'; // @phpstan-ignore return.type
	}

}

trait First
{

	use Foo, Bar;

}

trait Second
{

	use Foo, Bar;

}

trait Renaming
{

	use Foo {
		doFoo as renamed;
	}

}

class Consumer
{

	use First;
	use Second;
	use Renaming;

}
