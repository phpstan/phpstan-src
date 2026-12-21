<?php // lint >= 8.0

namespace Bug16011;

function f(string $name): mixed
{
	if (preg_match('/^p([a-z]+)?(x)?$/', $name, $m)) {
		if (!isset($m[1])) {
			$m[1] = false;
		}

		return $m;
	}

	return null;
}
