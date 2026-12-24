<?php

namespace FixStaticMethodNameCase;

class Foo
{

	public static function fooBar(): void
	{
		self::foobar();
		static::FOOBAR();
		self::fooBar();
	}

	public function doFoo(): void
	{
	}

}

class Bar extends Foo
{

	public function doFoo(): void
	{
		parent::dofoo();
		Foo::foobar();
		self::{'foobar'}();
	}

}

class MagicCallStatic
{

	private static function secret(): void
	{
	}

	public static function __callStatic(string $name, array $args)
	{
	}

}

trait FooTrait
{

	public function doBar(): void
	{
		self::inusingclass();
	}

}

class UsesTrait
{

	use FooTrait;

	public static function inUsingClass(): void
	{
	}

}

class AlsoUsesTrait
{

	use FooTrait;

	public static function InUsingClass(): void
	{
	}

}

MagicCallStatic::SECRET();
