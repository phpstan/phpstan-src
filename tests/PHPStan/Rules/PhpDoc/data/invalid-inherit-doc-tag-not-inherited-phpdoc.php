<?php declare(strict_types = 1);

namespace InvalidInheritDocTagNotInheritedPhpDoc;

use ArrayObject;
use Exception;

class MyException extends Exception
{

	/** @inheritDoc */
	public function __construct()
	{
		parent::__construct();
	}

}

/** @extends ArrayObject<int, string> */
class MyArrayObject extends ArrayObject
{

	/** @inheritDoc */
	public function __construct()
	{
		parent::__construct();
	}

}

trait NestedTrait
{

	/** @return positive-int */
	abstract public function g(): int;

}

trait ImplementsNestedTrait
{

	use NestedTrait;

	/** @inheritDoc */
	public function g(): int
	{
		return 1;
	}

}

class UsesImplementsNestedTrait
{

	use ImplementsNestedTrait;

}
