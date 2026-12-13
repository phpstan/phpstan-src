<?php // lint >= 8.1

namespace CallOnConcreteClass;

abstract class Factory
{

	/** @phpstan-call-on-concrete-class */
	public static function make(): static
	{
		return new static();
	}

	public static function untagged(): static
	{
		return new static();
	}

	public static function fromInside(): void
	{
		self::make();
		static::make();
		Factory::make();
	}

}

abstract class AbstractChild extends Factory
{

}

class Concrete extends AbstractChild
{

	public static function fromParent(): static
	{
		return parent::make();
	}

}

trait FactoryTrait
{

	/** @phpstan-call-on-concrete-class */
	public static function create(): static
	{
		return new static();
	}

}

abstract class UsesFactoryTrait
{

	use FactoryTrait;

}

class Calls
{

	/**
	 * @param class-string<Factory> $className
	 */
	public function doFoo(string $className): void
	{
		Factory::make();
		AbstractChild::make();
		Concrete::make();
		Factory::untagged();
		UsesFactoryTrait::create();
		$className::make();
		$callable = Factory::make(...);
		$callable = Concrete::make(...);
	}

}

abstract class Forwarding extends Factory
{

	/** @phpstan-call-on-concrete-class */
	public static function tagged(): static
	{
		return self::make();
	}

	public static function viaParent(): static
	{
		return parent::make();
	}

	public static function viaUntagged(): static
	{
		return self::untagged();
	}

	public static function firstClassCallable(): \Closure
	{
		return self::make(...);
	}

	public function instance(): static
	{
		return static::make();
	}

}

class StringCalls
{

	public function doFoo(): void
	{
		$abstract = Factory::class;
		$abstract::make();
		$abstract::make(...);
		$concrete = Concrete::class;
		$concrete::make();
		$either = rand(0, 1) === 0 ? Factory::class : Concrete::class;
		$either::make();
		$untagged = Factory::class;
		$untagged::untagged();
	}

}

abstract class UntaggedOverride extends Factory
{

	public static function make(): static
	{
		// the tag is not inherited
		return new static();
	}

}

function callUntaggedOverride(): void
{
	UntaggedOverride::make();
}
