<?php // lint >= 8.6

declare(strict_types = 1);

namespace UnionOfCallablesPartialApplication;

interface AorB {}

final class A implements AorB {}

final class B implements AorB {}

/**
 * @param (\Closure(A, int): void)|(\Closure(B, int): void) $closures
 * @param (\Closure(AorB, int): void)|(\Closure(A, int): void) $atLeastA
 */
function partiallyApply(\Closure $closures, \Closure $atLeastA): void
{
	$closures(new A(), ?);
	$closures(new B(), ?);

	$atLeastA(new A(), ?);
	$atLeastA(new B(), ?);
}
