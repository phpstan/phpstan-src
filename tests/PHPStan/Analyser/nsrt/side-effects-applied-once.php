<?php // lint >= 8.1

declare(strict_types = 1);

namespace SideEffectsAppliedOnce;

use function array_shift;
use function PHPStan\Testing\assertType;

class Counter
{

	public int|string $value = 0;

	public static int|string $total = 0;

}

function add(int $a, int $b = 0): int
{
	return $a + $b;
}

function shortTernary(): void
{
	$queue = ['a', null];
	assertType("'a'", array_shift($queue) ?: 'none');
	assertType('array{null}', $queue);

	$i = 1;
	assertType('1', $i++ ?: 5);
	assertType('2', ($i++) ?: 5);
	assertType('4', ($i += 1) ?: 5);

	$s = 'ab';
	assertType("'abc'", ($s .= 'c') ?: 5);
}

function foreachIteratee(): void
{
	$groups = [['a'], ['b']];
	foreach (array_shift($groups) as $value) {
		assertType("'a'", $value);
	}
	assertType("array{array{'b'}}", $groups);

	$lists = [[1], ['x']];
	$i = 0;
	foreach ($lists[$i++] as $value) {
		assertType('1', $value);
	}
	assertType('1', $i);
}

function switchCases(int $j): void
{
	$i = 1;
	switch ($j) {
		case ++$i:
			assertType('2', $j);
			break;
		case ++$i:
			assertType('3', $j);
			break;
		default:
			assertType('int<min, 1>|int<4, max>', $j);
	}
}

function firstClassCallable(): void
{
	$strlen = strlen(...);
	$strlen($x = 'abc');
	assertType("'abc'", $x);

	$i = 1;
	add(...)($i++, $i++);
	assertType('3', $i);

	$list = [1, 2, 3];
	add(...)(array_shift($list), array_shift($list));
	assertType('array{3}', $list);

	$x = 5;
	add(...)($x = 1, $x);
	assertType('1', $x);
}

function firstClassCallableWithProperty(Counter $counter): void
{
	$strlen = strlen(...);

	$counter->value = 'a';
	$strlen($counter->value = 'b');
	assertType("'b'", $counter->value);

	Counter::$total = 'a';
	$strlen(Counter::$total = 'b');
	assertType("'b'", Counter::$total);

	$counter->value = 1;
	add(...)($counter->value++, $counter->value++);
	assertType('3', $counter->value);
}
