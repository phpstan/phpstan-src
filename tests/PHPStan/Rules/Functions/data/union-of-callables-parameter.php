<?php declare(strict_types = 1);

namespace UnionOfCallablesParameter;

interface AorB {}

final class A implements AorB {}

final class B implements AorB {}

/**
 * @param (callable(A): void)|(callable(B): void) $callables
 * @param (callable(AorB): void)|(callable(A): void) $atLeastA
 * @param (\Closure(A): void)|(\Closure(B): void) $closures
 */
function unionOfCallables(callable $callables, callable $atLeastA, \Closure $closures): void
{
	$callables(new A());
	$callables(new B());

	$atLeastA(new A());
	$atLeastA(new B());

	$closures(new A());
	$closures(new B());
}
