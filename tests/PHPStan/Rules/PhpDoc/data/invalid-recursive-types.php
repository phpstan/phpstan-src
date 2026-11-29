<?php declare(strict_types = 1);

namespace InvalidRecursiveTypes;

/**
 * @param __recursion $outside
 * @param __recursive<int|__recursion> $unguarded
 * @param __recursive<array<int>> $withoutRecursion
 * @param __recursive<array<int>, string> $twoTypes
 * @param __recursive<array<int|__recursion>> $valid
 */
function doFoo($outside, $unguarded, $withoutRecursion, $twoTypes, $valid): void
{
}
