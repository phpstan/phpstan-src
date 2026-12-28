<?php declare(strict_types = 1);

namespace InvalidInheritDocTagUnknownAncestor;

class UnknownParent extends DoesNotExist
{

	/** @inheritDoc */
	public function g(): int
	{
		return 1;
	}

}

class UnknownGrandparent extends UnknownParent
{

	/** @inheritDoc */
	public function h(): int
	{
		return 1;
	}

}

class UnknownInterface implements DoesNotExistInterface
{

	/** @inheritDoc */
	public function g(): int
	{
		return 1;
	}

}

class UnknownTrait
{

	use DoesNotExistTrait;

	/** @inheritDoc */
	public function g(): int
	{
		return 1;
	}

}
