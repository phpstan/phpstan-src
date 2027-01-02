<?php // lint >= 8.1

namespace FixStaticMethodCallableNameCase;

class Foo
{

	public static function fooBar(): void
	{
		$a = self::foobar(...);
		$b = self::fooBar(...);
	}

}
