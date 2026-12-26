<?php

namespace BinaryOperandEvaluationOrder;

use function PHPStan\Testing\assertType;

class Counter
{

	public int $position = 0;

	/** @phpstan-impure */
	public function next(): int
	{
		return $this->position++;
	}

}

function leftSideChangesRightSide(): void
{
	$i = 0;
	assertType('1', $i++ + $i);
	assertType('1', $i);

	$i = 0;
	assertType('2', ++$i + $i);

	$i = 5;
	assertType('1', $i-- - $i);

	$i = 0;
	assertType('6', ($i = 3) + $i);

	$i = 0;
	assertType("'01'", $i++ . $i);

	$s = [5, 6];
	assertType('6', array_shift($s) + count($s));
}

function rightSideChangesLeftSide(): void
{
	// a variable is read when the operator runs, anything else before the right side
	$i = 0;
	assertType('1', $i + $i++);
	assertType('1', $i);

	$i = 1;
	assertType('6', $i + ($i = 3));

	$i = 0;
	assertType("'10'", $i . $i++);

	$i = 0;
	assertType('0', ($i + 0) + $i++);

	$s = [5, 6];
	assertType('7', count($s) + array_shift($s));
}

function comparisons(): void
{
	$i = 0;
	assertType('false', $i++ === $i);

	$i = 0;
	assertType('false', $i === $i++);

	$i = 0;
	assertType('true', $i++ !== $i);

	$i = 0;
	assertType('false', $i++ == $i);

	$i = 0;
	assertType('true', $i++ != $i);

	$i = 0;
	assertType('true', $i++ < $i);

	$i = 0;
	assertType('false', $i < $i++);

	$i = 0;
	assertType('true', $i > $i++);

	$i = 0;
	assertType('-1', $i++ <=> $i);
}

function branches(): void
{
	$i = 0;
	if ($i++ !== $i) {
		assertType('1', $i);
	}

	$i = 0;
	if ($i++ < $i) {
		assertType('1', $i);
	}

	$i = 0;
	if ($i > $i++) {
		assertType('1', $i);
	}

	$i = 0;
	if ($i++ != $i) {
		assertType('1', $i);
	}
}

function property(Counter $counter): void
{
	$counter->position = 0;
	assertType('bool', $counter->next() === $counter->position);

	$counter->position = 0;
	assertType('bool', $counter->position === $counter->next());

	$counter->position = 0;
	assertType('int', $counter->next() + $counter->position);
}

function nativeTypes(int $i): void
{
	/** @var 5 $j */
	$j = $i;
	assertType('11', $j++ + $j);
	assertType('int', ($i = $i + 1) + $i);
}
