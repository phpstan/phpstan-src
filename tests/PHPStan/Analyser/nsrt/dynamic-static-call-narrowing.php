<?php
namespace CoverageGapDynamicStaticCallNarrowing;

use function PHPStan\Testing\assertType;

final class A
{
	public static function get(): ?int
	{
		return null;
	}
}

function f(string $name): void
{
	if (A::$name() !== null) {
		assertType('mixed~null', A::$name()); // could be int
	}
	if (A::{'get'}() !== null) {
		assertType('int', A::{'get'}());
	}
}
