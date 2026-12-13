<?php
namespace CoverageGapB2UnknownClassStaticCallableString;
use function PHPStan\Testing\assertType;

function f(): void {
	$c = 'NonexistentClass::foo';
	assertType('mixed', $c());
	assertType('mixed', call_user_func($c));
}
