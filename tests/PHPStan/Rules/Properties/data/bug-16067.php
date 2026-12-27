<?php // lint >= 8.4

namespace Bug16067;

interface StringBackedEnum extends \BackedEnum
{
	public string $value { get; }
}

interface NamedEnum extends \UnitEnum
{
	public string $name { get; }
}

enum Status: string implements StringBackedEnum, NamedEnum
{
	case Ready = 'ready';
}
