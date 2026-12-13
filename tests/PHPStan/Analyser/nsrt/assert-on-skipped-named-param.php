<?php // lint >= 8.0
namespace CoverageGapAssertOnSkippedNamedParam;

use function PHPStan\Testing\assertType;

/** @phpstan-assert int $first */
function assertFirst(mixed $first = 0, mixed $second = null): void
{
}

function skipped(mixed $b): void
{
	assertFirst(second: $b);
	assertType('mixed', $b);
}
