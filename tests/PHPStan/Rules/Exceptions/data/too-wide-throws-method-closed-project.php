<?php

namespace TooWideThrowsMethodClosedProject;

class FooException extends \Exception
{

}

class BarException extends \Exception
{

}

class BazException extends \Exception
{

}

class ParentClass
{

	/**
	 * @throws FooException|BarException|BazException
	 */
	public function doFoo(): void
	{
		throw new FooException();
	}

	/**
	 * @throws FooException|BarException
	 */
	public function notOverridden(): void
	{
		throw new FooException();
	}

}

class ChildClass extends ParentClass
{

	/**
	 * @throws BarException
	 */
	public function doFoo(): void
	{
		throw new BarException();
	}

}
