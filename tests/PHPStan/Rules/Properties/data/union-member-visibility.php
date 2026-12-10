<?php

namespace UnionMemberVisibilityProperties;

class A
{

	public int $p = 1;

	public static int $sp = 1;

}

class C
{

	protected int $p = 1;

	protected static int $sp = 1;

}

class SubA extends A
{

	/**
	 * @param A|C $ac
	 */
	public function doFoo(object $ac): void
	{
		echo $ac->p;
		$ac->p = 2;
		echo $ac::$sp;
		$ac::$sp = 2;
	}

}

class Z
{

	private int $p = 1;

	private static int $sp = 1;

	/**
	 * @param A|Z $az
	 */
	public function doFoo(object $az): void
	{
		echo $az->p;
		$az->p = 2;
		echo $az::$sp;
		$az::$sp = 2;
	}

	/**
	 * @param Z|C $zc
	 */
	public function doBar(object $zc): void
	{
		echo $zc->p;
		$zc->p = 2;
		echo $zc::$sp;
		$zc::$sp = 2;
	}

}
