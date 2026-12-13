<?php
namespace CoverageGapFinallyLoopAssign;

use function PHPStan\Testing\assertType;

function g(): void
{
}

function inALoop(): void
{
	$t = null;
	try {
		g();
	} finally {
		foreach ([1, 2] as $i) {
			if ($i > rand(0, 3)) {
				$t = $i;
			}
		}
	}
	assertType('1|2|null', $t);
}
