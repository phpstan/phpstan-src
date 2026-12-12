<?php declare(strict_types = 1);

namespace Bug16012;

use function PHPStan\Testing\assertType;

/** @template T */
class Rel {}

/** @param \Closure(Rel<*>): void $cb */
function with(\Closure $cb): void {}

/** @param callable(Rel<*>): void $cb */
function withCallable(callable $cb): void {}

with(function (Rel $q): void {
	assertType('Bug16012\Rel<*>', $q);
});

withCallable(function (Rel $q): void {
	assertType('Bug16012\Rel<*>', $q);
});

with(function ($q): void {
	assertType('Bug16012\Rel<*>', $q);
});

with(fn (Rel $q) => assertType('Bug16012\Rel<*>', $q));

/** @template-covariant T */
class Cov {}

/** @param \Closure(Cov<mixed>): void $cb */
function withCov(\Closure $cb): void {}

withCov(function (Cov $q): void {
	assertType('Bug16012\Cov<mixed>', $q);
});

/** @param Rel<*> $r */
function returnType(Rel $r): void {
	$f = function () use ($r): Rel {
		return $r;
	};
	assertType('Closure(): Bug16012\Rel<*>', $f);
}

/** @extends Rel<int> */
class IntRel extends Rel {}

with(function (IntRel $q): void {
	assertType('Bug16012\IntRel', $q);
});
