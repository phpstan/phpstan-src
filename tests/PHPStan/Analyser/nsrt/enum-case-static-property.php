<?php // lint >= 8.1
namespace CoverageGapB2EnumCaseStaticProperty;
use function PHPStan\Testing\assertType;

enum Suit: string {
	case Hearts = 'h';
	case Spades = 's';
}

function f(): void {
	$c = Suit::Hearts;
	assertType('*ERROR*', $c::$value);
	assertType("'h'", $c->value);
	assertType("'Hearts'", $c->name);
}
