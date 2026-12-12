<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16012b;

use function PHPStan\Testing\assertType;

/** @template T */
class Rel {}

/** @template T */
class Builder {}

/** @param \Closure(Builder<*>|Rel<*>): void $cb */
function withEither(\Closure $cb): void {}

withEither(function (Builder|Rel $q): void {
	assertType('Bug16012b\Builder<*>|Bug16012b\Rel<*>', $q);
});

withEither(fn (Rel|Builder $q) => assertType('Bug16012b\Builder<*>|Bug16012b\Rel<*>', $q));
