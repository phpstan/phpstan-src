<?php

namespace UnionMemberVisibilityConstants;

class A
{

	public const K = 1;

}

class C
{

	protected const K = 1;

}

class SubA extends A
{

	/**
	 * @param A|C $ac
	 */
	public function doFoo(object $ac): void
	{
		echo $ac::K;
	}

}

class Z
{

	private const K = 1;

	/**
	 * @param A|Z $az
	 */
	public function doFoo(object $az): void
	{
		echo $az::K;
	}

	/**
	 * @param Z|C $zc
	 */
	public function doBar(object $zc): void
	{
		echo $zc::K;
	}

}
