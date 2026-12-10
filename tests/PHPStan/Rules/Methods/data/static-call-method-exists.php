<?php

namespace StaticCallMethodExists;

interface Controller
{

}

class WithInit
{

	public static function init(): void
	{
	}

}

class WithoutInit
{

}

class WithInstanceInit
{

	public function init(): void
	{
	}

}

class Foo
{

	public static function doFoo(Controller $controller): void
	{
		if (method_exists($controller, 'methodPost')) {
			$controller::methodPost();
		}
	}

	/** @param WithInit|WithoutInit $object */
	public static function doBar(object $object): void
	{
		if (method_exists($object, 'init')) {
			$object::init();
		}
	}

	/** @param WithInstanceInit|WithoutInit $object */
	public static function doBaz(object $object): void
	{
		if (method_exists($object, 'init')) {
			$object::init();
		}
	}

}
