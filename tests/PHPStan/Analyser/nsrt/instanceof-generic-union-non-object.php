<?php
namespace CoverageGapInstanceofGenericUnionNonObject;

use function PHPStan\Testing\assertType;

/** @template T */
interface Query
{
}

/**
 * @template T
 * @extends Query<T>
 */
class CacheableQuery implements Query
{
}

/** @param Query<int>|string $q */
function f($q): void
{
	if ($q instanceof CacheableQuery) {
		assertType('CoverageGapInstanceofGenericUnionNonObject\CacheableQuery<*>&CoverageGapInstanceofGenericUnionNonObject\Query<int>', $q); // could be CoverageGapInstanceofGenericUnionNonObject\CacheableQuery<int>
	} else {
		assertType('CoverageGapInstanceofGenericUnionNonObject\Query~CoverageGapInstanceofGenericUnionNonObject\CacheableQuery<int>|string', $q);
	}
}
