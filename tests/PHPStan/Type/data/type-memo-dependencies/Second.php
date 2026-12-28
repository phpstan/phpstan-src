<?php declare(strict_types = 1);

namespace TypeMemoDependencies;

function inSecond(Holder $holder): int
{
	return $holder->intersection->get()->value;
}
