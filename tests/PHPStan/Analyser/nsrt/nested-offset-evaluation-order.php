<?php

namespace NestedOffsetEvaluationOrder;

use function PHPStan\Testing\assertType;

class Foo
{

	/** @var array{array{10, 11}, array{20, 21}} */
	public array $list = [[10, 11], [20, 21]];

}

/** @return array{0, 1} */
function pair(int $i): array
{
	return [0, 1];
}

function nested(): void
{
	$g = [[10, 11, 12], [20, 21, 22], [30, 31, 32]];

	$i = 0;
	assertType('11', $g[$i++][$i++]);
	assertType('2', $i);

	$i = 0;
	assertType('11', $g[$i++][$i]);

	$i = 0;
	assertType('10', $g[$i + 0][$i++]);

	$i = 0;
	assertType('31', $g[$i = 2][$i - 1]);
}

function variablesAreReadLast(): void
{
	$g = [[10, 11, 12], [20, 21, 22], [30, 31, 32]];

	$i = 0;
	assertType('20', $g[$i][$i++]);

	$s = [0, 1];
	assertType('1', $s[array_shift($s)]);
}

function propertyReceiver(Foo $foo): void
{
	$i = 0;
	assertType('11', $foo->list[$i++][$i++]);
}

function callReceiver(): void
{
	$i = 0;
	assertType('0', pair($i++)[$i - 1]);

	$i = 0;
	assertType('1', pair($i++)[$i]);

	$i = 0;
	assertType('0', pair($i)[$i++]);
}

function existence(): void
{
	$g = [[10, 11, 12], [20, 21, 22]];

	$i = 0;
	assertType('11', $g[$i++][$i++] ?? null);
	assertType('2', $i);

	$i = 0;
	assertType('true', isset($g[$i++][$i++]));
	assertType('2', $i);

	$i = 0;
	assertType('false', isset($g[$i++][$i + 2]));
}

function writes(): void
{
	$g = [[10, 11], [20, 21]];
	$i = 0;
	assertType('11', $g[$i++][$i++]++);
	assertType('array{array{10, 12}, array{20, 21}}', $g);

	$g = [[10, 11], [20, 21]];
	$i = 0;
	unset($g[$i++][$i++]);
	assertType('array{array{10}, array{20, 21}}', $g);

	$g = [[2, 1], [4, 3]];
	$i = 0;
	$h = [[[2, 1], [4, 3]], [[6, 5], [8, 7]]];
	sort($h[$i++][$i++]);
	assertType('array{array{2, 1}, non-empty-list<3|4>}', $h[0]);
	assertType('array{array{6, 5}, array{8, 7}}', $h[1]);
}
