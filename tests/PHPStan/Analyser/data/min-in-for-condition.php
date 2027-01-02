<?php

namespace MinInForCondition;

// The analysis of the second loop never ended in 2.4.0 and 2.4.1: min(7, $n) was
// evaluated again and again to narrow its own type
function doFoo(int $k, int $m, bool $b): int
{
	$a = [];

	if ($b) {
		$n = $m;
		for ($i = 0; $i < min(7, $n); $i++) {
			$a[$k % 2] = 1;
		}
	}

	if ($a !== []) {
		for ($c = 0; $c < 7; $c++) {
		}

		return $c;
	}

	return 0;
}
