<?php

namespace FixMissingReturnTypeTrait;

class Animal {}
class Dog extends Animal {}
class Cat extends Animal {}

trait PrivateMethodInOneClass
{

	private function privateMethod()
	{
		return 1;
	}

}

final class UsesPrivateMethodInOneClass
{

	use PrivateMethodInOneClass;

}

trait ReturnsProperty
{

	private function getValue()
	{
		return $this->value;
	}

	public function getValuePublic()
	{
		return $this->value;
	}

}

final class IntValue
{

	use ReturnsProperty;

	private int $value = 1;

}

final class StringValue
{

	use ReturnsProperty;

	private string $value = 'foo';

}

trait ReturnsAnimal
{

	public function createAnimal()
	{
		return $this->animal;
	}

}

final class HasDog
{

	use ReturnsAnimal;

	private Dog $animal;

}

final class HasCat
{

	use ReturnsAnimal;

	private Cat $animal;

}

trait ReturnsThis
{

	public function fluent()
	{
		return $this;
	}

	public function newSelf()
	{
		return new self();
	}

}

final class FluentOne
{

	use ReturnsThis;

}

final class FluentTwo
{

	use ReturnsThis;

}

trait ReturnsMixedInOneClass
{

	private function get()
	{
		return $this->untyped;
	}

}

final class TypedProperty
{

	use ReturnsMixedInOneClass;

	private int $untyped = 1;

}

final class UntypedProperty
{

	use ReturnsMixedInOneClass;

	private $untyped = 1;

}

trait Nothing
{

	private function doNothing()
	{
	}

	public function list()
	{
		return [1, 2];
	}

}

final class UsesNothing
{

	use Nothing;

}

trait Overridable
{

	public function overridden()
	{
		return 1;
	}

	protected function notOverridden()
	{
		return 1;
	}

	private function privateInOverridableClass()
	{
		return 1;
	}

}

class UsesOverridable
{

	use Overridable;

}

class OverridesTraitMethod extends UsesOverridable
{

	public function overridden()
	{
		return 'foo';
	}

}

trait Aliased
{

	private function original()
	{
		return 1;
	}

}

final class UsesAliased
{

	use Aliased {
		original as aliased;
	}

}

trait Unused
{

	public function unused()
	{
		return 1;
	}

}
