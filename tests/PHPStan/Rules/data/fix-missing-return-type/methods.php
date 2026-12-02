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

class Error
{
}

class DeclaringParent
{

	/**
	 * @return Dog|Error
	 */
	public function getItem()
	{
		return new Dog();
	}

}

final class ChildViolatingParent extends DeclaringParent
{

	/**
	 * @return array|Error
	 */
	public function getItem()
	{
		return ['a' => 1];
	}

}

final class ChildWithinParent extends DeclaringParent
{

	/**
	 * @return array|Dog
	 */
	public function getItem()
	{
		return new Dog();
	}

}

class OverridableChildViolatingParent extends DeclaringParent
{

	/**
	 * @return array|Error
	 */
	public function getItem()
	{
		return ['a' => 1];
	}

}

interface ReturnsAnimals
{

	/**
	 * @return list<Animal>
	 */
	public function animals(): array;

}

final class ReturnsStrings implements ReturnsAnimals
{

	/**
	 * @return array
	 */
	public function animals(): array
	{
		return ['dog'];
	}

}

final class ReturnsDogs implements ReturnsAnimals
{

	/**
	 * @return array
	 */
	public function animals(): array
	{
		return [new Dog()];
	}

}

final class ChildWithDescribedReturn extends DeclaringParent
{

	/**
	 * Returns the item.
	 *
	 * @return array|Dog The dog.
	 */
	public function getItem()
	{
		return new Dog();
	}

}

class NativeParent
{

	public function make(): Animal
	{
		return new Animal();
	}

}

final class ChildOfNativeParent extends NativeParent
{

	public function make()
	{
		return new Dog();
	}

}

interface MakesAnimal
{

	public function make(): Animal;

}

final class MakesDog implements MakesAnimal
{

	public function make()
	{
		return new Dog();
	}

}

class UntypedParentOfNarrowerNativeChild
{

	public function get()
	{
		return new Animal();
	}

}

final class NarrowerNativeChild extends UntypedParentOfNarrowerNativeChild
{

	public function get(): Dog
	{
		return new Dog();
	}

}

class UntypedParentOfSameNativeChild
{

	public function get()
	{
		return new Animal();
	}

}

final class SameNativeChild extends UntypedParentOfSameNativeChild
{

	public function get(): Animal
	{
		return new Dog();
	}

}

class UntypedParentOfUntypedChild
{

	public function get()
	{
		return new Animal();
	}

}

final class UntypedChild extends UntypedParentOfUntypedChild
{

	public function get()
	{
		return new Dog();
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
