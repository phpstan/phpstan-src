<?php // lint >= 8.1

declare(strict_types = 1);

namespace Bug15905Php85;

enum Suit
{
	case Hearts;
	case Spades;
}

function compare(Suit $suit): void
{
	var_dump(Suit::Hearts <= Suit::Hearts);
	var_dump(Suit::Hearts >= Suit::Hearts);
	var_dump(Suit::Hearts <= true);

	if ($suit === Suit::Hearts && Suit::Hearts <= $suit) {
		echo "reached\n";
	}

	var_dump(Suit::Hearts < true);
	var_dump(Suit::Hearts > true);
	var_dump(Suit::Hearts >= true);
	var_dump(true < Suit::Hearts);
	var_dump(true <= Suit::Hearts);
	var_dump(true > Suit::Hearts);
	var_dump(true >= Suit::Hearts);
	var_dump(Suit::Hearts < false);
	var_dump(Suit::Hearts <= false);
	var_dump(Suit::Hearts > false);
	var_dump(Suit::Hearts >= false);
	var_dump(false < Suit::Hearts);
	var_dump(false <= Suit::Hearts);
	var_dump(false > Suit::Hearts);
	var_dump(false >= Suit::Hearts);
}

compare(Suit::Hearts);
