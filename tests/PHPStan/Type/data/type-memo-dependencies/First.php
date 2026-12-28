<?php declare(strict_types = 1);

namespace TypeMemoDependencies;

function inFirst(Holder $holder): int
{
	return $holder->intersection->get()->value;
}
