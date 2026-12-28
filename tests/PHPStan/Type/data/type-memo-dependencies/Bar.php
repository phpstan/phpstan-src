<?php declare(strict_types = 1);

namespace TypeMemoDependencies;

interface Bar
{

	/** @return ($a is 5 ? WithInt : WithString) */
	public function get(int $a = Defaults::VALUE): object;

}
