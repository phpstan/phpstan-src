<?php

namespace Bug14394Rule;

class Cl {
	/** @param list<mixed> $v2 */
	public static function test(float $v1, array $v2): void {
		if ($v1 == NAN) { echo "never reached\n"; }
		if ($v1 === NAN) { echo "never reached\n"; }
		if ($v2 == [NAN]) { echo "never reached\n"; }
		if ($v2 === [NAN]) { echo "never reached\n"; }
	}
}

function sameVariable(): void
{
	$n = NAN;
	if ($n === $n) { echo "never reached\n"; }
}
