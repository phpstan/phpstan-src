<?php declare(strict_types = 1);

namespace TypeMemoDependencies;

function inThird(Holder $holder): int
{
	return $holder->intersection->get()->value;
}
