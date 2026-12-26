<?php // lint >= 8.1

declare(strict_types = 1);

namespace AssignTargetWalkTerminating;

class Foo
{

	public static int $p = 0;

}

function neverReturns(): never
{
	exit();
}

function staticPropertyClass(): void
{
	neverReturns()::$p = 1;
	echo 'unreachable';
}

function staticPropertyName(): void
{
	Foo::${neverReturns()} = 1;
	echo 'unreachable';
}

function variableName(): void
{
	${neverReturns()} .= 'x';
	echo 'unreachable';
}

function arrayDimension(): void
{
	$a = [];
	$a[neverReturns()] = 1;
	echo 'unreachable';
}

function arrayDimensionAssignOp(): void
{
	$a = ['x' => 1];
	$a[neverReturns()] += 1;
	echo 'unreachable';
}

function foreachValue(): void
{
	$a = [];
	foreach ([1, 2] as $a[neverReturns()]) {
		echo 'x';
	}
	echo 'unreachable';
}

function foreachKey(): void
{
	$a = [];
	foreach ([1, 2] as $a[neverReturns()] => $v) {
		echo $v;
	}
	echo 'unreachable';
}

/** @param list<int> $list */
function foreachThatMayNotIterate(array $list): void
{
	$a = [];
	foreach ($list as $a[neverReturns()]) {
		echo 'x';
	}
	echo 'reachable';
}
