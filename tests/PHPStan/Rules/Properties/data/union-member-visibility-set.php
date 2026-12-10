<?php // lint >= 8.4

namespace UnionMemberVisibilitySet;

class A
{

	public int $p = 1;

}

class C
{

	public protected(set) int $p = 1;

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
	}

}
