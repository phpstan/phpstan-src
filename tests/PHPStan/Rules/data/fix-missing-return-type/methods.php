<?php

namespace FixMissingReturnTypeMethod;

class Animal {}
class Dog extends Animal {}
class Cat extends Animal {}

final class FinalClass
{

	public function returnsString()
	{
		return 'foo';
	}

	public function returnsThis()
	{
		return $this;
	}

	public function alwaysThrows()
	{
		throw new \Exception();
	}

	public static function create()
	{
		return new self();
	}

	/**
	 * @param list<int> $ints
	 */
	public static function createMany(array $ints)
	{
		return array_map(static fn (int $int) => new self(), $ints);
	}

}

class ParentClass
{

	private function privateMethod()
	{
		return 1;
	}

	public function overriddenWithString()
	{
		return 1;
	}

	public function createAnimal()
	{
		return new Dog();
	}

	public function overriddenByPhpDocOnly()
	{
		return 1;
	}

	public function notOverridden()
	{
		return [1, 2];
	}

	public function generator()
	{
		yield 1;
	}

	public function returnsThis()
	{
		return $this;
	}

}

class ChildClass extends ParentClass
{

	public function overriddenWithString()
	{
		return 'foo';
	}

	public function createAnimal()
	{
		return new Cat();
	}

	/**
	 * @return int
	 */
	public function overriddenByPhpDocOnly()
	{
		return 2;
	}

}

class IterableParent
{

	/**
	 * @return array
	 */
	public function items(int $i, string $s): array
	{
		return [$i];
	}

}

final class IterableChild extends IterableParent
{

	/**
	 * @return array
	 */
	public function items(int $i, string $s): array
	{
		return [$s];
	}

}
