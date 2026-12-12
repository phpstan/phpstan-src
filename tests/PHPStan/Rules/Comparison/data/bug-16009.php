<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug16009;

enum StringEnum: string
{
	case A = 'Foo';
	case B = 'Bar';
}

enum IntEnum: int
{
	case C = 1337;
}

function foo(StringEnum $var): void
{
	if ($var !== StringEnum::B->value) {
		echo 'compare against value of StringEnum';
	}
}

function bar(IntEnum $var): void
{
	if ($var !== IntEnum::C->value) {
		echo 'compare against value of IntEnum';
	}
}

function baz(StringEnum $var): void
{
	if ($var->value === 'Baz') {
		echo 'compare value of StringEnum';
	}
}

function qux(StringEnum $var): void
{
	if ($var->name === 'Z') {
		echo 'compare name of StringEnum';
	}
}
