<?php
namespace CoverageGapLoopStaticVar;

use function PHPStan\Testing\assertType;

function f(): void
{
	$i = 0;
	$count = 'start';
	while ($i < 3) {
		assertType("'start'|float|int", $count);
		static $count = 0;
		$count++;
		$i++;
	}
	assertType('(float|int)', $count); // could be float|int<1, max>
}
