<?php
namespace CoverageGapB2InArrayTrueUnknownValues;
use function PHPStan\Testing\assertType;

/**
 * @param non-empty-list<callable|false> $nonEmptyCallbacks
 */
function test(array $nonEmptyCallbacks): void {
	if (!in_array(true, $nonEmptyCallbacks)) {
		assertType('non-empty-list<(callable(): mixed)|false>', $nonEmptyCallbacks); // could be non-empty-list<false>
	}
}
