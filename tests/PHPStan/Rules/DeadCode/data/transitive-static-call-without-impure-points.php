<?php

namespace TransitiveStaticCallWithoutImpurePoints;

class Base
{

	public static function run()
	{
		static::hook();
	}

	public static function runSelf()
	{
		self::hook();
	}

	protected static function hook()
	{
	}

}

class Child extends Base
{

	protected static function hook()
	{
		echo 'x';
	}

}

final class FinalBase
{

	public static function run()
	{
		static::hook();
	}

	protected static function hook()
	{
	}

}

function test()
{
	Child::run();
	Child::runSelf();
	FinalBase::run();
}
