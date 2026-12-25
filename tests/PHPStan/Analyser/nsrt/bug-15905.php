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
