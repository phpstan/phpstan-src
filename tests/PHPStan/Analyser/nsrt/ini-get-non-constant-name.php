<?php
namespace CoverageGapB2IniGetNonConstant;
use function PHPStan\Testing\assertType;

function f(string $name): void {
	assertType('string|false', ini_get($name));
}
