<?php

namespace UnionMemberVisibilityMethods;

class A
{

	public function m(): void
	{
	}

	public static function s(): void
	{
	}

}

class C
{

	protected function m(): void
	{
	}

	protected static function s(): void
	{
	}

}

class SubA extends A
{

	/**
	 * @param A|C $ac
	 */
	public function doFoo(object $ac): void
	{
		$ac->m();
		$ac::s();
	}

}

class Z
{

	private function m(): void
	{
	}

	private static function s(): void
	{
	}

	/**
	 * @param A|Z $az
	 */
	public function doFoo(object $az): void
	{
		$az->m();
		$az::s();
	}

	/**
	 * @param Z|C $zc
	 */
	public function doBar(object $zc): void
	{
		$zc->m();
		$zc::s();
	}

}
