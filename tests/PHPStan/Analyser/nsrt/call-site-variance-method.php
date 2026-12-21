<?php // lint >= 8.1
namespace CoverageGapB1CallSiteVarianceMethod;

use function PHPStan\Testing\assertType;

class Animal {}
class Dog extends Animal {}

/** @template T */
interface Box
{
	/** @return T */
	public function get();

	/** @param T $value */
	public function put($value): void;
}

/**
 * @param Box<covariant Dog> $covariant
 * @param Box<contravariant Dog> $contravariant
 */
function f(Box $covariant, Box $contravariant): void
{
	assertType('CoverageGapB1CallSiteVarianceMethod\Dog', $covariant->get());
	assertType('Closure(never): void', $covariant->put(...));
	assertType('mixed', $contravariant->get());
	assertType('Closure(CoverageGapB1CallSiteVarianceMethod\Dog): void', $contravariant->put(...));
}
