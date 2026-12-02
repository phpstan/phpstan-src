<?php

namespace ErrorTypeWitness;

use function PHPStan\Testing\assertType;

function merged(): void
{
	$a = undefinedFunction();
	if (rand(0, 1)) {
		$a = 1;
	}

	assertType('*ERROR*+1', $a);
	echo strlen($a);

	if (!is_int($a)) {
		assertType('*ERROR*', $a);
	}
}

function ternary(bool $c): void
{
	$b = $c ? undefinedFunction() : [1];
	assertType('*ERROR*+array{1}', $b);
	echo strlen($b);

	$d = $c ? undefinedFunction() : 'foo';
	assertType("*ERROR*+'foo'", $d);
	echo strlen($d);
}
