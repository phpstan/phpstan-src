<?php
namespace CoverageGapB2RangeBool;
use function PHPStan\Testing\assertType;

function f(bool $flag): void {
	assertType('non-empty-list<(float|int|string)>', range($flag, 3)); // could be non-empty-list<int<0, 3>>
}
