<?php declare(strict_types = 1);

namespace Bug16032Rule;

function takesString(string $s): void
{
	echo $s;
}

function takesFloat(float $f): void
{
	echo $f;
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
	takesFloat($n);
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
	takesFloat($n);
}
