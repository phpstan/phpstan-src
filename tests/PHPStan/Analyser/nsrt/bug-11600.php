<?php declare(strict_types = 1);

namespace Bug11600;

use function PHPStan\Testing\assertType;

class HelloWorld
{
	/** @param array{foo: 1, bar: 2} $array */
	public static function sayHello(array $array): void
	{
		$a = array_values($array)[0];
		assertType('1|2', $a);
	}
}

$a = ['foo' => 1, 'bar' => 2];
$b = ['bar' => 2, 'foo' => 1];

HelloWorld::sayHello($a);
HelloWorld::sayHello($b);
