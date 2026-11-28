<?php declare(strict_types = 1);

namespace CallableTemplateCircularBound;

/**
 * @param callable<A of B, B of A>(A): B $cb
 * @param callable<T>(T): T $plain
 */
function f(callable $cb, callable $plain): void {}

class C
{
	/** @var callable<A of B, B of A>(A): B */
	public $p;
}
