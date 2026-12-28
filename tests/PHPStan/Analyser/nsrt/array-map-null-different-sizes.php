<?php
namespace CoverageGapB2ArrayMapDifferentSizes;
use function PHPStan\Testing\assertType;

function f(): void {
	assertType('non-empty-list<array{1|null, 2|3|null}>', array_map(null, ['a' => 1], [2, 3])); // could be array{array{1, 2}, array{null, 3}}
}
