<?php declare(strict_types = 1);

namespace Bug9620;

use ReflectionClass;

// this class is in /vendor
class A
{
	public function test(ReflectionClass $ref): void {}
}

// this class is in application in /src
class B extends A
{
	/**
	 * @param ReflectionClass<object> $ref
	 */
	public function test(ReflectionClass $ref): void {}
}
