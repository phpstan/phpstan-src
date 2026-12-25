<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15905Comparison;

enum Suit
{
	case Hearts;
	case Spades;
}

function compare(Suit $suit): void
{
	var_dump(Suit::Hearts <= Suit::Hearts);
	var_dump(Suit::Hearts >= Suit::Hearts);
	var_dump(Suit::Hearts < Suit::Hearts);
	var_dump(Suit::Hearts > Suit::Hearts);

	if ($suit === Suit::Hearts && Suit::Hearts <= $suit) {
		echo "reached\n";
	}
}

compare(Suit::Hearts);
