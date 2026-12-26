<?php

namespace VirtualAssignWalkedTarget;

use function PHPStan\Testing\assertType;

class Foo
{

	public int $q = 0;

	/** @var array<int, int> */
	public array $arr = [];

	public static int $p = 0;

}

function postIncDim(): void
{
	$a = [0, 0];
	$i = 0;
	$a[$i++]++;
	assertType('1', $i);
	assertType('array{1, 0}', $a);
}

function preIncDim(): void
{
	$a = [0, 0];
	$i = 0;
	++$a[$i++];
	assertType('1', $i);
	assertType('array{1, 0}', $a);
}

function postDecDim(): void
{
	$a = [0, 0];
	$i = 0;
	$a[$i++]--;
	assertType('1', $i);
	assertType('array{-1, 0}', $a);
}

function preDecDim(): void
{
	$a = [0, 0];
	$i = 0;
	--$a[$i++];
	assertType('1', $i);
	assertType('array{-1, 0}', $a);
}

function nestedDims(): void
{
	$a = [[0, 0], [0, 0]];
	$i = 0;
	$j = 1;
	$a[$i++][$j--]++;
	assertType('1', $i);
	assertType('0', $j);
	assertType('array{array{0, 1}, array{0, 0}}', $a);
}

function propertyDim(Foo $o): void
{
	$i = 0;
	$o->arr[$i++]--;
	assertType('1', $i);
}

/** @param list<Foo> $objects */
function propertyOfDim(array $objects): void
{
	$i = 0;
	++$objects[$i++]->q;
	assertType('1', $i);
}

/** @param array<int, class-string<Foo>> $classes */
function postIncStaticPropertyOfDim(array $classes): void
{
	$i = 0;
	$classes[$i++]::$p++;
	assertType('1', $i);
}

/** @param array<int, class-string<Foo>> $classes */
function preIncStaticPropertyOfDim(array $classes): void
{
	$i = 0;
	++$classes[$i++]::$p;
	assertType('1', $i);
}

function receiver(Foo $o): void
{
	$i = 0;
	(($i++) > 5 ? $o : $o)->q++;
	assertType('1', $i);
}

function dynamicName(): void
{
	$v0 = 1;
	$v1 = 1;
	$i = 0;
	${'v' . $i++}++;
	assertType('1', $i);
	assertType('2', $v0);
	assertType('1', $v1);
}

function assignOpControl(): void
{
	$a = [0, 0];
	$i = 0;
	$a[$i++] += 1;
	assertType('1', $i);
	assertType('array{1, 0}', $a);
}

/** @param list<string> $l */
function foreachTargetControl(array $l): void
{
	$a = [];
	$i = 0;
	foreach ($l as $a[$i++]) {
		assertType('int<1, max>', $i);
	}
}

function compositeDim(): void
{
	$a = ['k0' => 0, 'k1' => 0];
	$i = 0;
	$a['k' . $i++]++;
	assertType('1', $i);
	assertType('array{k0: 1, k1: 0}', $a);
}

function shortTernaryDim(): void
{
	$a = [0, 0];
	$i = 0;
	$a[$i ?: $i++]++;
	assertType('1', $i);
	assertType('array{1, 0}', $a);
}

function dimFromCall(): void
{
	$keys = [1, 0];
	$a = [5, 6];
	++$a[array_shift($keys)];
	assertType('array{0}', $keys);
	assertType('array{5, 7}', $a);
}

function dynamicPropertyName(Foo $o): void
{
	$i = 0;
	$names = ['q'];
	$o->{$names[$i++]}++;
	assertType('1', $i);
}

/** @param array<int, Foo> $objects */
function unsetOffsetOfProperty(array $objects): void
{
	$i = 0;
	unset($objects[$i++]->arr[3]);
	assertType('1', $i);
}

function unsetDim(): void
{
	$a = ['k0' => ['x' => 1], 'k1' => ['x' => 2]];
	$i = 0;
	unset($a['k' . $i++]['x']);
	assertType('1', $i);
	assertType('array{k0: array{}, k1: array{x: 2}}', $a);
}
