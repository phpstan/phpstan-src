<?php // lint >= 8.0

namespace TooWideMethodReturnTypeClosedProject;

class ParentClass
{

	public function returnsIntOrString(): int|string|null
	{
		return 1;
	}

	public function notOverridden(): int|string
	{
		return 1;
	}

	protected function overriddenWithoutUsingIt(): int|string
	{
		return 1;
	}

}

class ChildClass extends ParentClass
{

	public function returnsIntOrString(): int|string|null
	{
		return 'foo';
	}

	protected function overriddenWithoutUsingIt(): int
	{
		return 2;
	}

}

final class FinalClass
{

	public function doFoo(): int|string
	{
		return 1;
	}

}

class GrandChildClass extends ChildClass
{

	public function returnsIntOrString(): int|string|null
	{
		return null;
	}

}
