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

class GrandParent
{

	/**
	 * @return Dog|Cat|int|null
	 */
	public function chain()
	{
		return 1;
	}

}

class MiddleClass extends GrandParent
{

	/**
	 * @return Dog|int|null
	 */
	public function chain()
	{
		return new Dog();
	}

}

final class LeafClass extends MiddleClass
{

	/**
	 * @return Dog|int
	 */
	public function chain()
	{
		return 2;
	}

}

class NativeUnionParent
{

	public function get(): ?Animal
	{
		return new Dog();
	}

	public function getWithoutTag(): ?Animal
	{
		return new Dog();
	}

}

final class NativeUnionChild extends NativeUnionParent
{

	public function get(): ?Animal
	{
		return new Cat();
	}

	public function getWithoutTag(): Animal
	{
		return new Cat();
	}

}

class PhpDocPropertyParent
{

	/** @var string */
	protected $name = 'foo';

	public function setName(?string $name): void
	{
		$this->name = $name;
	}

	public function getName(): ?string
	{
		return $this->name;
	}

}

final class PhpDocPropertyChild extends PhpDocPropertyParent
{

	public function getName(): ?string
	{
		return 'child';
	}

}

class IncompatibleParent
{

	/**
	 * @return \Exception|\DateTimeImmutable
	 */
	public function get()
	{
		return rand(0, 1) ? new \Exception() : new \DateTimeImmutable();
	}

}

class IncompatibleChild extends IncompatibleParent
{

	/**
	 * @return array<int>|\Exception
	 */
	public function get()
	{
		return [];
	}

}

interface HasCurrent
{

	/**
	 * @return mixed
	 */
	public function current();

}

class ImplementsCurrent implements HasCurrent
{

	/**
	 * @return \stdClass|null
	 */
	public function current()
	{
		return new \stdClass();
	}

}

/**
 * @implements \Iterator<int, \stdClass>
 */
class GenericParentWithoutNull implements \Iterator
{

	/** @var list<\stdClass> */
	private $items = [];

	/** @var int */
	private $i = 0;

	/**
	 * @return \stdClass|null
	 */
	#[\ReturnTypeWillChange]
	public function current()
	{
		return $this->items[$this->i];
	}

	#[\ReturnTypeWillChange]
	public function key()
	{
		return $this->i;
	}

	public function next(): void
	{
		$this->i++;
	}

	public function rewind(): void
	{
		$this->i = 0;
	}

	public function valid(): bool
	{
		return isset($this->items[$this->i]);
	}

}
