<?php declare(strict_types = 1);

namespace InvalidInheritDocTagInAliasedTrait;

interface HasDoc
{

	/** @return positive-int */
	public function getFoo(): int;

}

trait InheritsInOneClass
{

	/** @inheritDoc */
	public
	function getFoo(): int
	{
		return 1;
	}

}

class InheritsWithoutAlias implements HasDoc
{

	use InheritsInOneClass;

}

class DoesNotInheritWithAlias
{

	use InheritsInOneClass {
		getFoo as renamed;
	}

}

trait NeverInherits
{

	/** @inheritDoc */
	public function getFoo(): int
	{
		return 1;
	}

}

class NeverInheritsWithoutAlias
{

	use NeverInherits;

}

class NeverInheritsWithAlias
{

	use NeverInherits {
		getFoo as renamed;
	}

}

interface HasDocForAlias
{

	/** @return positive-int */
	public function getBar(): int;

}

trait InheritsUnderAlias
{

	/** @inheritDoc */
	public function getFoo(): int
	{
		return 1;
	}

}

class ImplementsInterfaceWithAlias implements HasDocForAlias
{

	use InheritsUnderAlias {
		getFoo as getBar;
	}

}

trait InnerTrait
{

	/** @return positive-int */
	abstract public function innerMethod(): int;

}

trait OuterTrait
{

	use InnerTrait {
		innerMethod as outerMethod;
	}

}

abstract class ImplementsAliasedAbstractMethod
{

	use OuterTrait;

	/** @inheritDoc */
	public function outerMethod(): int
	{
		return 1;
	}

}
