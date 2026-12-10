<?php

namespace MissingExceptionUnionReceiver;

class A
{

	/** @throws \ReflectionException */
	public function m(): void
	{
	}

}

class B
{

	/** @throws \ReflectionException */
	public function m(): void
	{
	}

}

class Foo
{

	/** @param A|B $ab */
	public function doFoo(object $ab): void
	{
		$ab->m();
	}

}
