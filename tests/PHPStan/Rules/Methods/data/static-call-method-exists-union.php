<?php

namespace StaticCallMethodExistsUnion;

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

	/** @param 'StaticCallMethodExistsUnion\WithInit'|'StaticCallMethodExistsUnion\WithoutInit' $class */
	public static function doFoo(string $class): void
	{
		if (method_exists($class, 'init')) {
			$class::init();
		}
	}

	/** @param 'StaticCallMethodExistsUnion\WithInstanceInit'|'StaticCallMethodExistsUnion\WithoutInit' $class */
	public static function doBar(string $class): void
	{
		if (method_exists($class, 'init')) {
			$class::init();
		}
	}

}
