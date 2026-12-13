<?php
namespace CoverageGapInitializerArithmeticBitwise;

use function PHPStan\Testing\assertType;

final class Foo
{
	const NOT = ~1;
	const AND = 6 & 3;
	const XOR = 6 ^ 3;
	const PLUS = 2 + 3;
	const MUL = 2 * 3;
	const SHR = 16 >> 2;
}

function f(): void
{
	assertType('-2', Foo::NOT);
	assertType('2', Foo::AND);
	assertType('5', Foo::XOR);
	assertType('5', Foo::PLUS);
	assertType('6', Foo::MUL);
	assertType('4', Foo::SHR);
}
