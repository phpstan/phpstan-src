<?php // lint >= 8.0

namespace ParamAttributes;

#[\Attribute(\Attribute::TARGET_CLASS)]
class Foo
{

}

#[\Attribute(\Attribute::TARGET_PARAMETER)]
class Bar
{

}

#[\Attribute(\Attribute::TARGET_ALL)]
class Baz
{

}

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class Qux
{

}

class Lorem
{

	public function doFoo(
		#[Foo]
		$foo
	)
	{

	}

}

class Ipsum
{

	public function doFoo(
		#[Bar]
		$foo
	)
	{

	}

}

class Dolor
{

	public function doFoo(
		#[Baz]
		$foo
	)
	{

	}

}

class Sit
{

	public function __construct(
		#[Foo]
		public $foo,
		#[Bar]
		public $bar,
		#[Qux]
		public $qux,
		#[Qux]
		protected $qux2,
		#[Qux]
		private $qux3,
		#[Qux]
		$qux4
	)
	{

	}

}

/** @deprecated */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
class LegacyAttribute
{

}

/** @deprecated */
function legacy(#[LegacyAttribute] $value): void
{
}

class Service
{

	#[\Deprecated]
	public function legacy(#[LegacyAttribute] $value): void
	{
	}

	public function current(#[LegacyAttribute] $value): void
	{
	}

}

$closure = function (#[LegacyAttribute] $value): void {};
$arrow = fn (#[LegacyAttribute] $value) => $value;
