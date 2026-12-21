<?php // lint >= 8.0
namespace CoverageGapGenericClosureArgInfersCallTemplates;

use function PHPStan\Testing\assertType;

/**
 * @template R
 * @param \Closure<T>(T): R $cb
 * @return R
 */
function materialize(\Closure $cb): mixed
{
	return $cb(1);
}

/**
 * @template R
 * @param \Closure<T>(T, R): T $f
 * @return R
 */
function onlyGen(\Closure $f): mixed
{
	throw new \RuntimeException();
}

/**
 * @param \Closure<U>(U): int $int
 * @param \Closure<U, V = int>(U): string $more
 * @param \Closure<T>(T, string): T $g
 */
function f(\Closure $int, \Closure $more, \Closure $g): void
{
	assertType('int', materialize($int));
	assertType('string', materialize($more));
	assertType('string', onlyGen($g));
}
