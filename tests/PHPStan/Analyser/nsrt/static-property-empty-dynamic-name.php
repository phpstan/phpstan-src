<?php
namespace CoverageGapStaticPropertyEmptyName;

use function PHPStan\Testing\assertType;

class Holder
{
	public static int $number = 1;
}

/** @param ''|'number' $name */
function f(string $name): void
{
	assertType('*ERROR*', Holder::${''});
	assertType('*ERROR*', Holder::${$name}); // could be int
}
