<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15905;

use function PHPStan\Testing\assertType;

enum Suit
{
	case Hearts;
	case Spades;
}

function compare(Suit $suit): void
{
	assertType('true', Suit::Hearts <= Suit::Hearts);
	assertType('true', Suit::Hearts >= Suit::Hearts);
	assertType('false', Suit::Hearts < Suit::Hearts);
	assertType('false', Suit::Hearts > Suit::Hearts);
	assertType('bool', Suit::Hearts <= $suit);

	if ($suit === Suit::Hearts) {
		assertType('true', Suit::Hearts <= $suit);
		assertType('true', Suit::Hearts >= $suit);
	}
}

/**
 * @param bool|Suit $boolEnum
 * @param true|Suit $trueEnum
 * @param false|Suit $falseEnum
 */
function compareBooleanEnumUnions($boolEnum, $trueEnum, $falseEnum): void
{
	assertType('bool', $boolEnum < Suit::Hearts);
	assertType('bool', $boolEnum <= Suit::Hearts);
	assertType('bool', $boolEnum > Suit::Hearts);
	assertType('bool', $boolEnum >= Suit::Hearts);
	assertType('bool', Suit::Hearts < $boolEnum);
	assertType('bool', Suit::Hearts <= $boolEnum);
	assertType('bool', Suit::Hearts > $boolEnum);
	assertType('bool', Suit::Hearts >= $boolEnum);

	assertType('bool', $trueEnum < Suit::Hearts);
	assertType('bool', $trueEnum <= Suit::Hearts);
	assertType('false', $trueEnum > Suit::Hearts);
	assertType('bool', $trueEnum >= Suit::Hearts);
	assertType('false', Suit::Hearts < $trueEnum);
	assertType('bool', Suit::Hearts <= $trueEnum);
	assertType('bool', Suit::Hearts > $trueEnum);
	assertType('bool', Suit::Hearts >= $trueEnum);

	assertType('bool', $falseEnum < Suit::Hearts);
	assertType('bool', $falseEnum <= Suit::Hearts);
	assertType('false', $falseEnum > Suit::Hearts);
	assertType('bool', $falseEnum >= Suit::Hearts);
	assertType('false', Suit::Hearts < $falseEnum);
	assertType('bool', Suit::Hearts <= $falseEnum);
	assertType('bool', Suit::Hearts > $falseEnum);
	assertType('bool', Suit::Hearts >= $falseEnum);
}
