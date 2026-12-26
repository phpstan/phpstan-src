<?php declare(strict_types = 1);

namespace InvalidInheritDocTagInTrait;

interface HasDoc
{

	/** @return positive-int */
	public function g(): int;

}

trait T
{

	/** @inheritDoc */
	public function g(): int
	{
		return 1;
	}

}

class UsesIt implements HasDoc
{

	use T;

}

class UsesItWithoutParent
{

	use T;

}

trait Aliased
{

	/** @inheritDoc */
	public function g(): int
	{
		return 1;
	}

}

class UsesAliased implements HasDoc
{

	use Aliased {
		g as renamed;
	}

}

trait NeverInherits
{

	/** @inheritDoc */
	public function g(): int
	{
		return 1;
	}

}

class FirstNeverInherits
{

	use NeverInherits;

}

class SecondNeverInherits
{

	use NeverInherits;

}

trait ParentWithoutPhpDocTrait
{

	/** @inheritDoc */
	public function h(): int
	{
		return 1;
	}

}

interface WithoutDoc
{

	public function h(): int;

}

class UsesParentWithoutPhpDocTrait implements WithoutDoc
{

	use ParentWithoutPhpDocTrait;

}
