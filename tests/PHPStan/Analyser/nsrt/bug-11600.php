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

class ExplicitIntegerKeys
{

	/**
	 * @param array{1, 2} $implicit
	 * @param array{0: 1, 1: 2} $explicit
	 * @param array{1: 2, 0: 1} $explicitBackwards
	 * @param array{0: 1, 2: 2} $explicitWithGap
	 */
	public static function shapes(array $implicit, array $explicit, array $explicitBackwards, array $explicitWithGap): void
	{
		// the keys of `array{1, 2}` are 0 and 1 in this order: it is a list
		assertType('true', array_is_list($implicit));
		assertType('1', array_values($implicit)[0]);
		assertType('0', array_key_first($implicit));

		// `array{0: 1, 1: 2}` only says the keys 0 and 1 are present, in any order
		assertType('bool', array_is_list($explicit));
		assertType('1|2', array_values($explicit)[0]);
		assertType('0|1', array_key_first($explicit));

		assertType('bool', array_is_list($explicitBackwards));
		assertType('1|2', array_values($explicitBackwards)[0]);

		// no order of the keys 0 and 2 is a list
		assertType('false', array_is_list($explicitWithGap));
	}

	/**
	 * @param list{1: 2, 0: 1} $list
	 * @param array{1: 2, 0: 1}&list $intersection
	 */
	public static function lists(array $list, array $intersection): void
	{
		// a list has its keys in ascending order
		assertType('array{1, 2}', $list);
		assertType('0', array_key_first($list));
		assertType('array{1, 2}', $intersection);
		assertType('1', array_values($intersection)[0]);
	}

}
