<?php // lint >= 8.1

namespace ObjectTypeEnums;

use Countable;

enum FooEnum
{

	case FOO;
	case BAR;
	case BAZ;

}

enum CountableEnum implements Countable
{

	case A;

	public function count(): int
	{
		return 1;
	}

}
