<?php declare(strict_types = 1);

namespace FloatLoopWideningWithoutNan;

use function PHPStan\Testing\assertType;

/** @param list<float<-1, 1>> $steps */
function rangeBothWays(array $steps): void
{
	$position = 0.0;
	foreach ($steps as $step) {
		$position += $step;
	}
	assertType('float<min, max>', $position);
}

function constantsBothWays(int $limit): void
{
	$value = 0.0;
	for ($i = 0; $i < $limit; $i++) {
		$value = $i % 2 === 0 ? $value + 1.5 : $value - 2.5;
	}
	assertType('float<min, max>', $value);
}

/** @param list<float<-1, 1>> $steps */
function nanStaysWhenPresent(array $steps, bool $b): void
{
	$position = $b ? NAN : 0.0;
	foreach ($steps as $step) {
		$position += $step;
	}
	assertType('float', $position);
}

/** @param list<float<0, 1>> $steps */
function oneSided(array $steps): void
{
	$position = 0.0;
	foreach ($steps as $step) {
		$position += $step;
	}
	assertType('float<0.0, max>', $position);
}
