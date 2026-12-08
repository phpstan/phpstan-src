<?php // lint >= 8.1

namespace ObjectTypeEnums;

enum FooEnum
{

	case FOO;
	case BAR;
	case BAZ;

}

interface BackedEnumInterface extends \BackedEnum
{
}
