<?php // lint >= 8.1

namespace FixMethodCallableNameCase;

class Foo
{

	public function fooBar(): void
	{
		$a = $this->foobar(...);
		$b = $this->fooBar(...);
	}

}
