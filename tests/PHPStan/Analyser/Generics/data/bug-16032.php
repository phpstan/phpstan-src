<?php

namespace Bug16032;

use function PHPStan\Testing\assertType;

function takesString(string $s): void
{
	echo $s;
}

/** @param list<string> $items */
function unrelatedVariableOfTheSameName(array $items): void
{
	$next = (function (): \Closure {
		$label = 0;
		return function () use (&$label): int {
			return ++$label;
		};
	})();
	foreach ($items as $label) {
		$next();
		assertType('string', $label);
		takesString($label);
	}
}

function calledAfterUnset(): void
{
	$n = 0;
	$f = function () use (&$n): void {
		$n = 'x';
	};
	unset($n);
	$n = 1.5;
	$f();
	assertType('1.5', $n);
	echo round($n);
}

function calledAfterAssignRef(float $other): void
{
	$n = 0;
	$f = function () use (&$n): void {
		$n = 'x';
	};
	$n = &$other;
	$f();
	assertType('float', $n);
}

/** @param list<float> $items */
function calledAfterForeachByRef(array $items): void
{
	$n = 0;
	$f = function () use (&$n): void {
		$n = 'x';
	};
	foreach ($items as &$n) {
		$f();
		assertType('float', $n);
	}
}

function calledAfterGlobal(): void
{
	$n = 0;
	$f = function () use (&$n): void {
		$n = 'x';
	};
	global $n;
	$n = 1.5;
	$f();
	assertType('1.5', $n);
}

function calledAfterStatic(): void
{
	$n = 0;
	$f = function () use (&$n): void {
		$n = 'x';
	};
	/** @var float $n */
	static $n = 1.5;
	$f();
	assertType('float', $n);
}

function calledWhileStillBound(): void
{
	$n = 0;
	$f = function () use (&$n): void {
		$n = 'x';
	};
	$n = 1.5;
	$f();
	assertType("1.5|'x'", $n);
	if (rand(0, 1)) {
		unset($n);
		$n = 2;
	}
	$f();
	assertType("1.5|2|'x'", $n);
}

function calledAfterUnsetInOneBranch(): void
{
	$n = 0;
	$f = function () use (&$n): void {
		$n = 'x';
	};
	$n = 1.5;
	if (rand(0, 1)) {
		unset($n);
		$n = 2;
	}
	$f();
	assertType("1.5|2|'x'", $n);
}

function boundInOneBranch(): void
{
	$n = 1.5;
	$f = static function (): void {};
	if (rand(0, 1)) {
		$f = function () use (&$n): void {
			$n = 'x';
		};
	}
	$n = 2.5;
	$f();
	assertType("2.5|'x'", $n);
}
