<?php

namespace FixTooWideReturnTypeMethod;

class Animal {}
class Dog extends Animal {}
class Cat extends Animal {}

final class FinalClass
{

	public function nullable(): ?Dog
	{
		return new Dog();
	}

	/**
	 * @return Dog|Cat|null
	 */
	public function phpDoc(): ?Animal
	{
		return new Dog();
	}

}

class ParentClass
{

	private function privateMethod(): ?Dog
	{
		return new Dog();
	}

	/**
	 * @return Dog|Cat|null
	 */
	public function narrowedByChild()
	{
		return new Dog();
	}

	/**
	 * @return Dog|Cat|null
	 */
	public function childDeclaresCat()
	{
		return new Dog();
	}

	public function nativeNullable(): ?Dog
	{
		return new Dog();
	}

	public function notOverridden(): ?Dog
	{
		$this->privateMethod();
		return new Dog();
	}

}

class ChildClass extends ParentClass
{

	/**
	 * @return Dog|null
	 */
	public function narrowedByChild()
	{
		return new Dog();
	}

	/**
	 * @return Dog|Cat
	 */
	public function childDeclaresCat()
	{
		return new Dog();
	}

	public function nativeNullable(): ?Dog
	{
		return null;
	}

}

class NativeParent
{

	public function get(): ?Animal
	{
		return null;
	}

}

final class FinalChildOfNativeParent extends NativeParent
{

	/**
	 * @return Dog|null
	 */
	public function get(): ?Animal
	{
		return new Dog();
	}

}
