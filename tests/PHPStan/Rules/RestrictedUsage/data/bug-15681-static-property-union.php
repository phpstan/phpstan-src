<?php // lint >= 8.1

namespace Bug15681StaticPropertyUnion;

class Request
{

	public string $foo = '';

}

class StaticRequest
{

	public static string $foo = '';

}

/**
 * @param StaticRequest|Request $x
 */
function test(StaticRequest|Request $x): void
{
	echo $x::$foo;
}
