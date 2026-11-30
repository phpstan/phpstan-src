<?php

namespace TooWideMethodParameterOutClosedProject;

class ParentClass
{

	/**
	 * @param-out int|string|null $p
	 */
	public function doFoo(?int &$p): void
	{
		$p = 1;
	}

	/**
	 * @param-out int|string $p
	 */
	public function notOverridden(?int &$p): void
	{
		$p = 1;
	}

}

class ChildClass extends ParentClass
{

	/**
	 * @param-out int|string|null $q
	 */
	public function doFoo(?int &$q): void
	{
		$q = 'foo';
	}

}
