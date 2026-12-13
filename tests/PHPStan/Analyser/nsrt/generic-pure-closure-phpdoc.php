<?php // lint >= 8.0
namespace CoverageGapGenericPureClosure;

use function PHPStan\Testing\assertType;

final class Holder
{
	/** @param pure-Closure<T>(T): T $id */
	public function __construct(public \Closure $id)
	{
	}
}

function f(Holder $holder): void
{
	assertType('5', ($holder->id)(5));
	assertType("'a'", ($holder->id)('a'));
}
