<?php declare(strict_types = 1);

namespace UndefinedPropertyReadTwice;

class Foo
{

	/** @var int|null */
	public $property;

}

class Bar
{

}

class Test
{

	/** @param Foo|Bar $union */
	public function instanceProperty(object $object, Foo $foo, $union): void
	{
		$value = $object->undefined;
		echo $object->undefined;

		$value = $foo->undefined;
		echo $foo->undefined;

		$value = $union->property;
		echo $union->property;
	}

	public function staticProperty(): void
	{
		$value = Foo::$undefined;
		echo Foo::$undefined;
	}

}
