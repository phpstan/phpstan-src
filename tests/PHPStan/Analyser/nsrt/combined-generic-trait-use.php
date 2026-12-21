<?php // lint >= 8.0
namespace CoverageGapB2TwoGenericTraitUses;
use function PHPStan\Testing\assertType;

/** @template T */
trait First {
	/** @return T */
	abstract public function first(): mixed;
}

/** @template U */
trait Second {
	/** @return U */
	abstract public function second(): mixed;
}

abstract class C {
	/**
	 * @use First<int>
	 * @use Second<string>
	 */
	use First, Second;
}

function f(C $c): void {
	assertType('int', $c->first());
	assertType('string', $c->second());
}
