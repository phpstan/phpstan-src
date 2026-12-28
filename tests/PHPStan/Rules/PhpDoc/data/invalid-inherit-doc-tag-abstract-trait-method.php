<?php declare(strict_types = 1);

namespace InvalidInheritDocTagAbstractTraitMethod;

interface HasDoc
{

	/** @return positive-int */
	public function f(): int;

}

interface WithoutDoc
{

	public function f(): int;

}

trait NoParent
{

	/** @inheritDoc */
	abstract public function f(): int;

}

abstract class UsesNoParent
{

	use NoParent;

}

trait ParentWithoutPhpDoc
{

	/** @inheritDoc */
	abstract public function f(): int;

}

abstract class UsesParentWithoutPhpDoc implements WithoutDoc
{

	use ParentWithoutPhpDoc;

}

trait ParentWithPhpDoc
{

	/** @inheritDoc */
	abstract public function f(): int;

}

abstract class UsesParentWithPhpDoc implements HasDoc
{

	use ParentWithPhpDoc;

}
