<?php // lint >= 8.1

declare(strict_types = 1);

namespace ExplicitMixedArray;

use function PHPStan\Testing\assertType;

/** @param callable(array<mixed>): mixed $cb */
function withArray(callable $cb): void
{
}

withArray(fn (array $a) => assertType('array<mixed>', $a));

withArray(function (array $a): void {
	assertType('array<mixed>', $a);
});

/** @param callable(iterable<mixed>): mixed $cb */
function withIterable(callable $cb): void
{
}

// an iterable is described without its explicit mixed
withIterable(fn (iterable $i) => assertType('array<mixed>', [...$i]));

/** @param callable(array): mixed $cb */
function withImplicit(callable $cb): void
{
}

withImplicit(fn (array $a) => assertType('array', $a));
